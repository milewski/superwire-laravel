<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use Generator;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\StreamInterface;

final class SseResponse
{
    private const int DEFAULT_CHUNK_SIZE = 8192;

    private string $lineBuffer = '';

    private string $dataBuffer = '';

    private bool $hasData = false;

    private int $frameByteCount = 0;

    private int $dataByteCount = 0;

    private ?string $eventName = null;

    private ?int $eventIdentifier = null;

    private function __construct(
        private readonly ?string $runIdentifier,
        private readonly ExecutorRuntimeLimits $limits,
    )
    {
    }

    /**
     * @return Generator<int, ExecutorEvent>
     */
    public static function parse(
        StreamInterface $responseBody,
        int $chunkSize = self::DEFAULT_CHUNK_SIZE,
        ?string $runIdentifier = null,
        ?ExecutorRuntimeLimits $limits = null,
    ): Generator
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('The SSE chunk size must be greater than zero.');
        }

        $parser = new self($runIdentifier, $limits ?? new ExecutorRuntimeLimits());

        while (!$responseBody->eof()) {
            $chunk = $responseBody->read($chunkSize);

            if ($chunk === '') {
                continue;
            }

            foreach ($parser->consumeBytes($chunk) as $event) {
                yield $event;
            }
        }

        foreach ($parser->finish() as $event) {
            yield $event;
        }
    }

    /**
     * @return Generator<int, ExecutorEvent>
     */
    private function consumeBytes(string $chunk): Generator
    {
        $chunkByteCount = strlen($chunk);
        $chunkOffset = 0;

        while ($chunkOffset < $chunkByteCount) {
            $lineFeedPosition = strpos($chunk, "\n", $chunkOffset);

            if ($lineFeedPosition === false) {
                $this->appendLineFragment($chunk, $chunkOffset, $chunkByteCount - $chunkOffset);

                return;
            }

            $this->appendLineFragment($chunk, $chunkOffset, $lineFeedPosition - $chunkOffset);
            $line = $this->lineBuffer;
            $this->lineBuffer = '';
            $chunkOffset = $lineFeedPosition + 1;

            if (str_ends_with($line, "\r")) {
                $line = substr($line, 0, -1);
            }

            $event = $this->consumeLine($line);

            if ($event !== null) {
                yield $event;
            }
        }
    }

    private function appendLineFragment(string $chunk, int $offset, int $length): void
    {
        $remainingLineBytes = $this->limits->maximumSseLineBytes - strlen($this->lineBuffer);

        if ($length > $remainingLineBytes) {
            throw $this->protocolFailure(sprintf(
                'SSE line exceeded the configured limit of %d bytes.',
                $this->limits->maximumSseLineBytes,
            ));
        }

        $this->lineBuffer .= substr($chunk, $offset, $length);
    }

    /**
     * @return Generator<int, ExecutorEvent>
     */
    private function finish(): Generator
    {
        if (strlen($this->lineBuffer) > $this->limits->maximumSseLineBytes) {
            throw $this->protocolFailure(sprintf(
                'SSE line exceeded the configured limit of %d bytes.',
                $this->limits->maximumSseLineBytes,
            ));
        }

        if ($this->lineBuffer !== '') {
            $line = str_ends_with($this->lineBuffer, "\r")
                ? substr($this->lineBuffer, 0, -1)
                : $this->lineBuffer;

            $this->lineBuffer = '';
            $event = $this->consumeLine($line);

            if ($event !== null) {
                yield $event;
            }
        }

        $event = $this->dispatchEvent();

        if ($event !== null) {
            yield $event;
        }
    }

    private function consumeLine(string $line): ?ExecutorEvent
    {
        $this->accountFrameLine($line);

        if ($line === '') {
            return $this->dispatchEvent();
        }

        if (str_starts_with($line, ':')) {
            return null;
        }

        $fieldSeparatorPosition = strpos($line, ':');

        if ($fieldSeparatorPosition === false) {
            $fieldName = $line;
            $fieldValue = '';
        } else {
            $fieldName = substr($line, 0, $fieldSeparatorPosition);
            $fieldValue = substr($line, $fieldSeparatorPosition + 1);

            if (str_starts_with($fieldValue, ' ')) {
                $fieldValue = substr($fieldValue, 1);
            }
        }

        if ($fieldName === 'data') {
            $this->appendData($fieldValue);
        } elseif ($fieldName === 'event') {
            if ($this->eventName !== null) {
                throw $this->protocolFailure('SSE frame contains more than one `event` field.');
            }

            $this->eventName = $fieldValue;
        } elseif ($fieldName === 'id') {
            if ($this->eventIdentifier !== null) {
                throw $this->protocolFailure('SSE frame contains more than one `id` field.');
            }

            $this->eventIdentifier = $this->parseEventIdentifier($fieldValue);
        }

        return null;
    }

    private function parseEventIdentifier(string $fieldValue): int
    {
        $significantDigits = ltrim($fieldValue, '0');
        $maximumInteger = (string) PHP_INT_MAX;

        if ($fieldValue === ''
            || !ctype_digit($fieldValue)
            || $significantDigits === ''
            || strlen($significantDigits) > strlen($maximumInteger)
            || (strlen($significantDigits) === strlen($maximumInteger) && strcmp($significantDigits, $maximumInteger) > 0)) {
            throw $this->protocolFailure('SSE frame `id` must be a positive integer supported by this PHP runtime.');
        }

        return (int) $fieldValue;
    }

    private function dispatchEvent(): ?ExecutorEvent
    {
        if (!$this->hasData) {
            $this->resetFrame();

            return null;
        }

        $encodedPayload = $this->dataBuffer;
        $eventName = $this->eventName;
        $eventIdentifier = $this->eventIdentifier;
        $this->resetFrame();

        if ($eventIdentifier === null) {
            throw new ExecutorProtocolException('SSE data frame is missing its required `id` field.');
        }

        if ($eventName === null || $eventName === '') {
            throw new ExecutorProtocolException(
                'SSE data frame is missing its required `event` field.',
                eventIdentifier: $eventIdentifier,
            );
        }

        try {
            $decodedPayload = json_decode($encodedPayload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ExecutorProtocolException(
                sprintf('Malformed SSE data JSON: %s', $exception->getMessage()),
                eventKind: $eventName,
                eventIdentifier: $eventIdentifier,
                previous: $exception,
            );
        }

        if (!is_array($decodedPayload) || !str_starts_with(ltrim($encodedPayload), '{')) {
            throw new ExecutorProtocolException(
                'SSE data must decode to a JSON object.',
                eventKind: $eventName,
                eventIdentifier: $eventIdentifier,
            );
        }

        $payloadKind = $decodedPayload[ 'kind' ] ?? null;

        if (!is_string($payloadKind) || $payloadKind !== $eventName) {
            throw new ExecutorProtocolException(
                sprintf('SSE frame event `%s` does not match its data envelope kind.', $eventName),
                eventKind: $eventName,
                eventIdentifier: $eventIdentifier,
            );
        }

        return ExecutorEvent::fromArray(
            $decodedPayload,
            runIdentifier: $this->runIdentifier,
            eventIdentifier: $eventIdentifier,
        );
    }

    private function resetFrame(): void
    {
        $this->dataBuffer = '';
        $this->hasData = false;
        $this->frameByteCount = 0;
        $this->dataByteCount = 0;
        $this->eventName = null;
        $this->eventIdentifier = null;
    }

    private function accountFrameLine(string $line): void
    {
        $lineByteCount = strlen($line) + 1;

        if ($lineByteCount > $this->limits->maximumSseFrameBytes - $this->frameByteCount) {
            throw $this->protocolFailure(sprintf(
                'SSE frame exceeded the configured limit of %d bytes.',
                $this->limits->maximumSseFrameBytes,
            ));
        }

        $this->frameByteCount += $lineByteCount;
    }

    private function appendData(string $fieldValue): void
    {
        $separator = $this->hasData ? "\n" : '';
        $appendedByteCount = strlen($separator) + strlen($fieldValue);

        if ($appendedByteCount > $this->limits->maximumSseDataBytes - $this->dataByteCount) {
            throw $this->protocolFailure(sprintf(
                'SSE data exceeded the configured limit of %d bytes.',
                $this->limits->maximumSseDataBytes,
            ));
        }

        $this->dataBuffer .= $separator . $fieldValue;
        $this->dataByteCount += $appendedByteCount;
        $this->hasData = true;
    }

    private function protocolFailure(string $message): ExecutorProtocolException
    {
        return new ExecutorProtocolException(
            $message,
            eventKind: $this->eventName,
            eventIdentifier: $this->eventIdentifier,
        );
    }
}
