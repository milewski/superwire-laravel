<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Tests\Runtime;

use Closure;
use GuzzleHttp\Psr7\PumpStream;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\StreamInterface;
use Superwire\Laravel\Enums\ExecutorEventKind;
use Superwire\Laravel\Runtime\ExecutorProtocolException;
use Superwire\Laravel\Runtime\ExecutorRuntimeLimits;
use Superwire\Laravel\Runtime\SseResponse;
use Superwire\Laravel\Tests\TestCase;

final class SseResponseTest extends TestCase
{
    private const int TIMESTAMP_MS = 1_750_000_000_000;
    private const string RUN_IDENTIFIER = '018f1f34-2b2a-7b77-a053-41dbd544eeb6';

    #[DataProvider('chunkedEventStreamProvider')]
    public function test_it_parses_compliant_event_streams_across_arbitrary_byte_boundaries(
        array $chunks,
        array $expectedPayloads,
        array $expectedEventIdentifiers,
    ): void
    {
        $events = iterator_to_array(SseResponse::parse(
            self::chunkedStream($chunks),
            7,
            self::RUN_IDENTIFIER,
        ));
        $actualPayloads = array_map(static fn ($event): array => $event->toArray(), $events);
        $actualEventIdentifiers = array_map(static fn ($event): ?int => $event->eventIdentifier, $events);

        $this->assertSame($expectedPayloads, $actualPayloads);
        $this->assertSame($expectedEventIdentifiers, $actualEventIdentifiers);

        foreach ($events as $event) {
            $this->assertSame(self::RUN_IDENTIFIER, $event->runIdentifier);
        }
    }

    public static function chunkedEventStreamProvider(): iterable
    {
        $startedPayload = self::payload(ExecutorEventKind::WorkflowStarted);
        $completedPayload = self::payload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'output' => [ 'message' => 'done' ], 'duration_ms' => 0 ],
        );

        yield 'LF frames and optional data spacing' => [
            [
                self::frame($startedPayload, 1, dataPrefix: 'data:'),
                self::frame($completedPayload, 2),
            ],
            [ $startedPayload, $completedPayload ],
            [ 1, 2 ],
        ];

        $multilinePayload = self::payload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'output' => [ 'message' => 'multiline' ], 'duration_ms' => 3 ],
        );
        $encodedMultilinePayload = json_encode($multilinePayload, JSON_THROW_ON_ERROR);
        $splitPosition = strpos($encodedMultilinePayload, ',');
        $multilineFrame = implode("\r\n", [
            ': workflow stream active',
            'id: 7',
            'event: workflow_completed',
            'retry: 1000',
            'data: ' . substr($encodedMultilinePayload, 0, $splitPosition + 1),
            'data:' . substr($encodedMultilinePayload, $splitPosition + 1),
            '',
            '',
        ]);

        yield 'CRLF comments fields and multiline data' => [
            [ $multilineFrame ],
            [ $multilinePayload ],
            [ 7 ],
        ];

        $unicodePayload = self::payload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'output' => [ 'message' => 'café 🐬' ], 'duration_ms' => 8 ],
        );
        $unicodeFrame = self::frame($unicodePayload, 9, encodeFlags: JSON_UNESCAPED_UNICODE);

        yield 'single-byte chunks preserve UTF-8' => [
            str_split($unicodeFrame, 1),
            [ $unicodePayload ],
            [ 9 ],
        ];

        yield 'EOF dispatches a final unterminated event' => [
            [ rtrim(self::frame($startedPayload, 11), "\n") ],
            [ $startedPayload ],
            [ 11 ],
        ];

        yield 'fields without data are ignored without leaking metadata' => [
            [
                "event: workflow_started\nid: 99\n: comment\n\n",
                self::frame($startedPayload, 12),
            ],
            [ $startedPayload ],
            [ 12 ],
        ];
    }

    public function test_it_yields_the_first_event_before_reading_to_eof(): void
    {
        $firstPayload = self::payload(ExecutorEventKind::WorkflowStarted);
        $secondPayload = self::payload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'output' => 'done', 'duration_ms' => 1 ],
        );
        $firstFrame = self::frame($firstPayload, 1);
        $readChunkCount = 0;
        $responseBody = self::chunkedStream(
            [ $firstFrame, self::frame($secondPayload, 2) ],
            static function () use (&$readChunkCount): void {
                $readChunkCount++;
            },
        );
        $events = SseResponse::parse($responseBody, strlen($firstFrame), self::RUN_IDENTIFIER);

        $events->rewind();

        $this->assertSame(1, $readChunkCount);
        $this->assertFalse($responseBody->eof());
        $this->assertSame($firstPayload, $events->current()->toArray());
        $this->assertSame(1, $events->current()->eventIdentifier);

        $events->next();

        $this->assertSame(2, $readChunkCount);
        $this->assertSame($secondPayload, $events->current()->toArray());
        $this->assertSame(2, $events->current()->eventIdentifier);
    }

    public function test_it_accepts_a_server_maximum_event_when_the_frame_is_fragmented(): void
    {
        $output = str_repeat('x', ExecutorRuntimeLimits::SERVER_MAXIMUM_SERIALIZED_PUBLIC_EVENT_BYTES - 512);
        $payload = self::payload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'output' => $output, 'duration_ms' => 1 ],
        );
        $frame = self::frame($payload, 15);

        $this->assertLessThanOrEqual(ExecutorRuntimeLimits::SERVER_MAXIMUM_SERIALIZED_PUBLIC_EVENT_BYTES, strlen($frame));

        $events = iterator_to_array(SseResponse::parse(
            self::chunkedStream(str_split($frame, 127)),
            31,
            self::RUN_IDENTIFIER,
        ));

        $this->assertCount(1, $events);
        $this->assertSame($output, $events[ 0 ]->output());
        $this->assertSame(15, $events[ 0 ]->eventIdentifier);
    }

    #[DataProvider('malformedDataProvider')]
    public function test_it_fails_explicitly_for_malformed_event_data(string $eventStream, string $expectedMessage): void
    {
        $this->expectException(ExecutorProtocolException::class);
        $this->expectExceptionMessage($expectedMessage);

        iterator_to_array(SseResponse::parse(self::chunkedStream([ $eventStream ]), 3));
    }

    public static function malformedDataProvider(): iterable
    {
        yield 'invalid JSON' => [
            "id: 1\nevent: workflow_started\ndata: not-json\n\n",
            'Malformed SSE data JSON',
        ];
        yield 'JSON array instead of object' => [
            "id: 1\nevent: workflow_started\ndata: []\n\n",
            'JSON object',
        ];
        yield 'empty data field' => [
            "id: 1\nevent: workflow_started\ndata\n\n",
            'Malformed SSE data JSON',
        ];
        yield 'missing identifier' => [
            "event: workflow_started\ndata: {\"kind\":\"workflow_started\",\"timestamp_ms\":1750000000000}\n\n",
            'missing its required `id`',
        ];
        yield 'missing event name' => [
            "id: 1\ndata: {\"kind\":\"workflow_started\",\"timestamp_ms\":1750000000000}\n\n",
            'missing its required `event`',
        ];
        yield 'non-numeric identifier' => [
            "id: event-1\nevent: workflow_started\ndata: {}\n\n",
            'positive integer',
        ];
        yield 'mismatched event name' => [
            "id: 1\nevent: workflow_completed\ndata: {\"kind\":\"workflow_started\",\"timestamp_ms\":1750000000000}\n\n",
            'does not match',
        ];
    }

    public function test_it_reports_unknown_event_context_without_leaking_a_value_error(): void
    {
        $eventStream = "id: 23\nevent: future_event\ndata: {\"kind\":\"future_event\",\"timestamp_ms\":1750000000000}\n\n";

        try {
            iterator_to_array(SseResponse::parse(self::chunkedStream([ $eventStream ]), 3));
            $this->fail('unknown executor event should throw');
        } catch (ExecutorProtocolException $exception) {
            $this->assertSame('future_event', $exception->eventKind);
            $this->assertSame(23, $exception->eventIdentifier);
        }
    }

    #[DataProvider('oversizedStreamProvider')]
    public function test_it_bounds_line_frame_and_buffered_multiline_data(
        string $eventStream,
        ExecutorRuntimeLimits $limits,
        string $expectedMessage,
        int $expectedEventIdentifier,
    ): void
    {
        try {
            iterator_to_array(SseResponse::parse(
                self::chunkedStream(str_split($eventStream, 7)),
                7,
                self::RUN_IDENTIFIER,
                $limits,
            ));
            $this->fail('oversized SSE input should throw');
        } catch (ExecutorProtocolException $exception) {
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());
            $this->assertSame(ExecutorEventKind::WorkflowCompleted->value, $exception->eventKind);
            $this->assertSame($expectedEventIdentifier, $exception->eventIdentifier);
        }
    }

    public static function oversizedStreamProvider(): iterable
    {
        $payload = self::payload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'output' => str_repeat('large-output-', 20), 'duration_ms' => 0 ],
        );
        $frame = self::frame($payload, 41);

        yield 'single line' => [
            $frame,
            new ExecutorRuntimeLimits(
                maximumSseLineBytes: 80,
                maximumSseFrameBytes: 10_000,
                maximumSseDataBytes: 10_000,
            ),
            'SSE line exceeded',
            41,
        ];
        yield 'complete frame' => [
            $frame,
            new ExecutorRuntimeLimits(
                maximumSseLineBytes: 1_000,
                maximumSseFrameBytes: 80,
                maximumSseDataBytes: 10_000,
            ),
            'SSE frame exceeded',
            41,
        ];

        $encodedPayload = json_encode($payload, JSON_THROW_ON_ERROR);
        $splitPosition = strpos($encodedPayload, ',');
        $multilineFrame = implode("\n", [
            'id: 42',
            'event: workflow_completed',
            'data: ' . substr($encodedPayload, 0, $splitPosition + 1),
            'data: ' . substr($encodedPayload, $splitPosition + 1),
            '',
            '',
        ]);

        yield 'buffered multiline data' => [
            $multilineFrame,
            new ExecutorRuntimeLimits(
                maximumSseLineBytes: 1_000,
                maximumSseFrameBytes: 10_000,
                maximumSseDataBytes: strlen($encodedPayload) - 1,
            ),
            'SSE data exceeded',
            42,
        ];
    }

    public function test_it_rejects_non_positive_chunk_sizes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        iterator_to_array(SseResponse::parse(self::chunkedStream([]), 0));
    }

    private static function payload(ExecutorEventKind $kind, ?array $data = null): array
    {
        $payload = [
            'kind' => $kind->value,
            'timestamp_ms' => self::TIMESTAMP_MS,
        ];

        if ($data !== null) {
            $payload[ 'data' ] = $data;
        }

        return $payload;
    }

    private static function frame(
        array $payload,
        int $eventIdentifier,
        string $dataPrefix = 'data: ',
        int $encodeFlags = 0,
    ): string
    {
        return implode("\n", [
            'id: ' . $eventIdentifier,
            'event: ' . $payload[ 'kind' ],
            $dataPrefix . json_encode($payload, JSON_THROW_ON_ERROR | $encodeFlags),
            '',
            '',
        ]);
    }

    /**
     * @param list<string> $chunks
     */
    private static function chunkedStream(array $chunks, ?Closure $onChunkRead = null): StreamInterface
    {
        $remainingChunks = $chunks;

        return new PumpStream(static function (int $requestedByteCount) use (&$remainingChunks, $onChunkRead): string|false {
            if ($remainingChunks === []) {
                return false;
            }

            $onChunkRead?->__invoke();

            return array_shift($remainingChunks);
        });
    }
}
