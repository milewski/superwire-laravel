<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Tests\Runtime;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Superwire\Laravel\Enums\ExecutorDiagnosticCode;
use Superwire\Laravel\Runtime\ExecutorRuntimeLimits;
use Superwire\Laravel\Runtime\WorkflowTransportIdentity;
use Superwire\Laravel\Enums\ExecutorEventKind;
use Superwire\Laravel\Runtime\ExecutorProtocolException;
use Superwire\Laravel\Runtime\RemoteWorkflowExecutor;
use Superwire\Laravel\Runtime\WorkflowExecutionException;
use Superwire\Laravel\Tests\TestCase;

final class RemoteWorkflowExecutorTest extends TestCase
{
    private const int TIMESTAMP_MS = 1_750_000_000_000;
    private const string RUN_IDENTIFIER = '018f1f34-2b2a-7b77-a053-41dbd544eeb6';

    private RemoteWorkflowExecutor $executor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->executor = new RemoteWorkflowExecutor('http://localhost:13703', 300);
    }

    public function test_it_sends_execute_payload_and_returns_output(): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response([
                'output' => [ 'summary' => 'Test summary' ],
            ]),
        ]);

        $result = $this->executor->execute(
            base64_encode('workflow'),
            [ 'project_id' => 1 ],
            [ 'api_key' => 'test' ],
            'tenant-1:report-9',
        );

        $this->assertSame([ 'summary' => 'Test summary' ], $result->output);
        $this->assertSame([
            'input_count' => 1,
            'cache_key_provided' => true,
            'retained_history_event_count' => 0,
        ], $result->context->toArray());
        $this->assertArrayNotHasKey('history', $result->toArray());
        $this->assertStringNotContainsString('api_key', json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('tenant-1:report-9', json_encode($result, JSON_THROW_ON_ERROR));

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return $request->url() === 'http://localhost:13703/execute'
                && $payload[ 'input' ] === [ 'project_id' => 1 ]
                && $payload[ 'secrets' ] === [ 'api_key' => 'test' ]
                && $payload[ 'options' ] === [ 'cache_key' => 'tenant-1:report-9' ];
        });
    }

    public function test_it_sends_empty_runtime_maps_as_json_objects(): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response([ 'output' => null ]),
        ]);

        $this->executor->execute(base64_encode('workflow'));

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return $payload[ 'input' ] instanceof stdClass
                && $payload[ 'secrets' ] instanceof stdClass
                && !array_key_exists('options', $payload);
        });
    }

    #[DataProvider('typedHttpErrorProvider')]
    public function test_it_exposes_typed_http_statuses(
        int $status,
        string $code,
        string $stage,
        array $subject,
    ): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response([
                'error' => self::diagnostic($code, $stage, 'Executor rejected the request', $subject),
            ], $status),
        ]);

        try {
            $this->executor->execute(base64_encode('workflow'));
            $this->fail('typed HTTP failure should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertSame($status, $exception->httpStatus);
            $this->assertSame($code, $exception->diagnostic?->code->value);
            $this->assertSame('Executor rejected the request', $exception->diagnostic?->message);
        }
    }

    public static function typedHttpErrorProvider(): iterable
    {
        yield 'bad request' => [ 400, 'invalid_input', 'input', [ 'type' => 'workflow' ] ];
        yield 'unknown run' => [ 404, 'unknown_run', 'stream', [ 'type' => 'stream' ] ];
        yield 'history gap' => [ 409, 'stream_gap', 'stream', [ 'type' => 'stream' ] ];
        yield 'expired stream' => [ 410, 'stream_expired', 'stream', [ 'type' => 'stream' ] ];
        yield 'stream capacity' => [ 503, 'stream_capacity_exceeded', 'stream', [ 'type' => 'stream' ] ];
        yield 'provider failure' => [
            502,
            'model_provider_failed',
            'model',
            [ 'type' => 'provider', 'agent_name' => 'writer' ],
        ];
    }

    #[DataProvider('malformedHttpErrorProvider')]
    public function test_it_rejects_malformed_http_error_envelopes(string $body): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response($body, 500, [ 'Content-Type' => 'application/json' ]),
        ]);

        try {
            $this->executor->execute(base64_encode('workflow'));
            $this->fail('malformed HTTP failure should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertSame(500, $exception->httpStatus);
            $this->assertNull($exception->diagnostic);
            $this->assertNotNull($exception->getPrevious());
            $this->assertStringContainsString('malformed typed error envelope', $exception->getMessage());
        }
    }

    public static function malformedHttpErrorProvider(): iterable
    {
        yield 'plain text' => [ 'Internal server error' ];
        yield 'JSON list' => [ '[]' ];
        yield 'missing error' => [ '{}' ];
        yield 'unknown diagnostic code' => [ json_encode([
            'error' => self::diagnostic('future_error', 'internal', 'Unknown error', [ 'type' => 'workflow' ]),
        ], JSON_THROW_ON_ERROR) ];
    }

    public function test_it_collects_lossless_stream_event_history_and_transport_context(): void
    {
        $payloads = [
            self::eventPayload(ExecutorEventKind::WorkflowStarted),
            self::eventPayload(
                ExecutorEventKind::WorkflowCompleted,
                [ 'output' => [ 'summary' => 'done' ], 'duration_ms' => 0 ],
            ),
        ];

        $this->fakeEventStream($payloads);

        $result = $this->executor->executeStreamToResult(base64_encode('workflow'));

        $this->assertSame([ 'summary' => 'done' ], $result->output);
        $this->assertSame($payloads, $result->toSensitiveDebugArray()[ 'history' ]);
        $this->assertSame(2, $result->retainedHistoryEventCount());
        $this->assertSame(2, $result->context->retainedHistoryEventCount);
        $this->assertInstanceOf(WorkflowTransportIdentity::class, $result->transportIdentity);
        $this->assertSame(self::RUN_IDENTIFIER, $result->transportIdentity->runIdentifier);
        $this->assertSame(2, $result->transportIdentity->terminalEventIdentifier);
        $this->assertArrayNotHasKey('history', $result->toArray());
        $this->assertArrayNotHasKey('transport_identity', $result->toArray());
    }

    public function test_it_reports_typed_failed_stream_responses_before_parsing(): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response([
                'error' => self::diagnostic('invalid_input', 'input', 'Missing required input', [ 'type' => 'workflow' ]),
            ], 400),
        ]);

        try {
            iterator_to_array($this->executor->executeStream(base64_encode('workflow')));
            $this->fail('failed stream response should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertSame(400, $exception->httpStatus);
            $this->assertSame(ExecutorDiagnosticCode::InvalidInput, $exception->diagnostic?->code);
        }
    }

    public function test_it_reports_failure_events_from_a_successful_stream_response(): void
    {
        $failurePayload = self::eventPayload(
            ExecutorEventKind::WorkflowFailed,
            [ 'duration_ms' => 0 ],
            'Model unavailable',
        );
        $this->fakeEventStream([ $failurePayload ]);

        try {
            $this->executor->executeStreamToResult(base64_encode('workflow'));
            $this->fail('workflow failure should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertSame(ExecutorEventKind::WorkflowFailed, $exception->eventKind);
            $this->assertSame(1, $exception->eventIdentifier);
            $this->assertSame(self::RUN_IDENTIFIER, $exception->runIdentifier);
        }
    }

    public function test_it_reports_typed_cancellation_without_optional_duration(): void
    {
        $cancellationPayload = self::eventPayload(
            ExecutorEventKind::WorkflowCancelled,
            message: 'Workflow execution was cancelled',
        );
        $this->fakeEventStream([ $cancellationPayload ]);

        try {
            $this->executor->executeStreamToResult(base64_encode('workflow'));
            $this->fail('workflow cancellation should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertSame(ExecutorDiagnosticCode::Cancelled, $exception->diagnostic?->code);
            $this->assertSame(ExecutorEventKind::WorkflowCancelled, $exception->eventKind);
            $this->assertSame(1, $exception->eventIdentifier);
        }
    }

    public function test_it_stops_immediately_on_stream_history_loss(): void
    {
        $gapPayload = self::eventPayload(ExecutorEventKind::StreamGap, message: 'Stream history gap');
        $this->fakeEventStream([
            self::eventPayload(ExecutorEventKind::WorkflowStarted),
            $gapPayload,
        ]);

        try {
            $this->executor->executeStreamToResult(base64_encode('workflow'));
            $this->fail('stream gap should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertSame(ExecutorDiagnosticCode::StreamGap, $exception->diagnostic?->code);
            $this->assertSame(ExecutorEventKind::StreamGap, $exception->eventKind);
            $this->assertSame(2, $exception->eventIdentifier);
            $this->assertSame(self::RUN_IDENTIFIER, $exception->runIdentifier);
        }
    }

    #[DataProvider('incompleteStreamProvider')]
    public function test_it_rejects_streams_without_exactly_one_final_terminal_event(
        string $eventStream,
        string $expectedMessage,
    ): void
    {
        $this->fakeRawEventStream($eventStream);

        $this->expectException(WorkflowExecutionException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->executor->executeStreamToResult(base64_encode('workflow'));
    }

    public static function incompleteStreamProvider(): iterable
    {
        $startedPayload = self::eventPayload(ExecutorEventKind::WorkflowStarted);
        $completedPayload = self::eventPayload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'output' => 'done', 'duration_ms' => 0 ],
        );

        yield 'clean EOF without terminal' => [ self::eventStream([ $startedPayload ]), 'before a terminal' ];
        yield 'truncated terminal JSON' => [
            self::eventStream([ $startedPayload ]) . "id: 2\nevent: workflow_completed\ndata: {\"kind\":",
            'protocol failure',
        ];
        yield 'event after terminal' => [
            self::eventStream([ $completedPayload, $startedPayload ]),
            'after its terminal',
        ];
    }

    public function test_it_rejects_unknown_stream_events_with_protocol_context(): void
    {
        $futureEventStream = "id: 31\nevent: future_event\ndata: {\"kind\":\"future_event\",\"timestamp_ms\":1750000000000}\n\n";
        $this->fakeRawEventStream($futureEventStream);

        try {
            $this->executor->executeStreamToResult(base64_encode('workflow'));
            $this->fail('unknown stream event should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertSame(31, $exception->eventIdentifier);
            $this->assertSame(self::RUN_IDENTIFIER, $exception->runIdentifier);
            $this->assertInstanceOf(ExecutorProtocolException::class, $exception->getPrevious());
        }
    }

    #[DataProvider('historyLimitProvider')]
    public function test_it_observes_the_terminal_event_before_reporting_bounded_history_overflow(
        ExecutorRuntimeLimits $limits,
        string $expectedMessage,
    ): void
    {
        $this->executor = new RemoteWorkflowExecutor('http://localhost:13703', 300, $limits);
        $this->fakeEventStream([
            self::eventPayload(ExecutorEventKind::WorkflowStarted),
            self::eventPayload(
                ExecutorEventKind::WorkflowCompleted,
                [ 'output' => [ 'summary' => 'done' ], 'duration_ms' => 0 ],
            ),
        ]);

        try {
            $this->executor->executeStreamToResult(base64_encode('workflow'));
            $this->fail('bounded history overflow should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());
            $this->assertStringContainsString('terminal `workflow_completed` event was observed', $exception->getMessage());
            $this->assertSame(ExecutorEventKind::WorkflowCompleted, $exception->eventKind);
            $this->assertSame(2, $exception->eventIdentifier);
            $this->assertSame(self::RUN_IDENTIFIER, $exception->runIdentifier);
        }
    }

    public static function historyLimitProvider(): iterable
    {
        yield 'event count' => [
            new ExecutorRuntimeLimits(
                maximumHistoryEvents: 1,
                maximumHistoryBytes: 1_000_000,
            ),
            '1 events',
        ];
        yield 'encoded bytes' => [
            new ExecutorRuntimeLimits(
                maximumHistoryEvents: 10,
                maximumHistoryBytes: 1,
            ),
            '1 bytes',
        ];
    }

    public function test_it_wraps_oversized_sse_input_with_typed_transport_context(): void
    {
        $this->executor = new RemoteWorkflowExecutor(
            'http://localhost:13703',
            300,
            new ExecutorRuntimeLimits(
                maximumSseLineBytes: 100,
                maximumSseFrameBytes: 10_000,
                maximumSseDataBytes: 10_000,
            ),
        );
        $this->fakeEventStream([
            self::eventPayload(ExecutorEventKind::WorkflowStarted),
            self::eventPayload(
                ExecutorEventKind::WorkflowCompleted,
                [ 'output' => str_repeat('large-output-', 30), 'duration_ms' => 0 ],
            ),
        ]);

        try {
            $this->executor->executeStreamToResult(base64_encode('workflow'));
            $this->fail('oversized SSE line should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertStringContainsString('SSE line exceeded', $exception->getMessage());
            $this->assertSame(ExecutorEventKind::WorkflowCompleted, $exception->eventKind);
            $this->assertSame(2, $exception->eventIdentifier);
            $this->assertSame(self::RUN_IDENTIFIER, $exception->runIdentifier);
            $this->assertInstanceOf(ExecutorProtocolException::class, $exception->getPrevious());
        }
    }

    #[DataProvider('validationResponseProvider')]
    public function test_it_preserves_valid_validation_responses(bool $valid, ?string $details): void
    {
        Http::fake([
            'localhost:13703/validate' => Http::response([
                'valid' => $valid,
                'details' => $details,
            ]),
        ]);

        $result = $this->executor->validate(base64_encode('workflow'), [ 'api_key' => 'secret' ]);

        $this->assertSame($valid, $result->valid);
        $this->assertSame($details, $result->details);
        $this->assertSame([ 'secret_count' => 1 ], $result->context);

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return $request->url() === 'http://localhost:13703/validate'
                && isset($payload[ 'workflow_source_base64' ])
                && !array_key_exists('input', $payload)
                && $payload[ 'secrets' ] === [ 'api_key' => 'secret' ];
        });
    }

    public static function validationResponseProvider(): iterable
    {
        yield 'valid without details' => [ true, null ];
        yield 'invalid with details' => [ false, 'Unknown model' ];
    }

    #[DataProvider('malformedValidationResponseProvider')]
    public function test_it_rejects_malformed_successful_validation_responses(
        string $responseBody,
        string $expectedMessage,
    ): void
    {
        Http::fake([
            'localhost:13703/validate' => Http::response($responseBody, 200, [ 'Content-Type' => 'application/json' ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->executor->validate(base64_encode('workflow'));
    }

    public static function malformedValidationResponseProvider(): iterable
    {
        yield 'malformed JSON' => [ 'not-json', 'malformed JSON' ];
        yield 'JSON list' => [ '[]', 'not a JSON object' ];
        yield 'missing valid field' => [ '{}', 'malformed successful response' ];
        yield 'invalid details type' => [ '{"valid":true,"details":7}', 'malformed successful response' ];
    }

    public function test_it_preserves_a_valid_format_response(): void
    {
        Http::fake([
            'localhost:13703/format' => Http::response([
                'valid' => true,
                'formatted_workflow_source' => "output {\n    greeting: \"ok\"\n}",
            ]),
        ]);

        $result = $this->executor->format(base64_encode('workflow'));

        $this->assertTrue($result->valid);
        $this->assertSame("output {\n    greeting: \"ok\"\n}", $result->formattedSource);
    }

    #[DataProvider('malformedFormatResponseProvider')]
    public function test_it_rejects_malformed_successful_format_responses(string $responseBody, string $expectedMessage): void
    {
        Http::fake([
            'localhost:13703/format' => Http::response($responseBody, 200, [ 'Content-Type' => 'application/json' ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->executor->format(base64_encode('workflow'));
    }

    public static function malformedFormatResponseProvider(): iterable
    {
        yield 'malformed JSON' => [ 'not-json', 'malformed JSON' ];
        yield 'JSON scalar' => [ 'true', 'not a JSON object' ];
        yield 'missing source' => [ '{"valid":true}', 'malformed successful response' ];
        yield 'invalid valid field' => [ '{"valid":"true","formatted_workflow_source":"output {}"}', 'malformed successful response' ];
    }

    #[DataProvider('failedOperationProvider')]
    public function test_validation_and_format_expose_typed_http_failures(string $path, string $method): void
    {
        Http::fake([
            "localhost:13703/{$path}" => Http::response([
                'error' => self::diagnostic('invalid_workflow', 'planning', 'Workflow is invalid', [ 'type' => 'workflow' ]),
            ], 400),
        ]);

        try {
            $this->executor->{$method}(base64_encode('workflow'));
            $this->fail('typed operation failure should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertSame(400, $exception->httpStatus);
            $this->assertSame(ExecutorDiagnosticCode::InvalidWorkflow, $exception->diagnostic?->code);
        }
    }

    public static function failedOperationProvider(): iterable
    {
        yield 'validation' => [ 'validate', 'validate' ];
        yield 'formatting' => [ 'format', 'format' ];
    }

    private function fakeEventStream(array $payloads): void
    {
        $this->fakeRawEventStream(self::eventStream($payloads));
    }

    private function fakeRawEventStream(string $eventStream): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response(
                $eventStream,
                200,
                [
                    'Content-Type' => 'text/event-stream; charset=utf-8',
                    'x-superwire-run-id' => self::RUN_IDENTIFIER,
                ],
            ),
        ]);
    }

    private static function eventPayload(
        ExecutorEventKind $kind,
        ?array $data = null,
        ?string $message = null,
    ): array
    {
        if ($kind->requiresFailureEnvelope()) {
            $message ??= $kind->value;
        }

        $payload = [
            'kind' => $kind->value,
            'timestamp_ms' => self::TIMESTAMP_MS,
        ];

        if ($message !== null) {
            $payload[ 'message' ] = $message;
        }

        if ($kind->requiresFailureEnvelope()) {
            $payload[ 'diagnostic' ] = match ($kind) {
                ExecutorEventKind::WorkflowFailed => self::diagnostic(
                    'model_provider_failed',
                    'model',
                    $message,
                    [ 'type' => 'provider', 'agent_name' => 'writer' ],
                ),
                ExecutorEventKind::WorkflowCancelled => self::diagnostic(
                    'cancelled',
                    'cancellation',
                    $message,
                    [ 'type' => 'workflow' ],
                ),
                ExecutorEventKind::StreamGap => self::diagnostic(
                    'stream_gap',
                    'stream',
                    $message,
                    [
                        'type' => 'stream',
                        'requested_after' => 1,
                        'oldest_available' => 3,
                    ],
                ),
                default => throw new \LogicException(sprintf('Unsupported test failure event `%s`.', $kind->value)),
            };
        }

        if ($data !== null) {
            $payload[ 'data' ] = $data;
        }

        return $payload;
    }

    private static function diagnostic(string $code, string $stage, string $message, array $subject): array
    {
        return [
            'code' => $code,
            'stage' => $stage,
            'severity' => 'error',
            'retryability' => 'never',
            'message' => $message,
            'subject' => $subject,
        ];
    }

    /**
     * @param list<array<string, mixed>> $payloads
     */
    private static function eventStream(array $payloads): string
    {
        $frames = [];

        foreach ($payloads as $payloadIndex => $payload) {
            $frames[] = implode("\n", [
                'id: ' . ($payloadIndex + 1),
                'event: ' . $payload[ 'kind' ],
                'data: ' . json_encode($payload, JSON_THROW_ON_ERROR),
                '',
                '',
            ]);
        }

        return implode('', $frames);
    }
}
