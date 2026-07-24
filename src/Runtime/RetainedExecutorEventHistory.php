<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use JsonException;

final class RetainedExecutorEventHistory
{
    /**
     * @var list<array<string, mixed>>
     */
    private array $entries = [];

    private int $encodedByteCount = 0;

    private ?string $limitFailure = null;

    public function __construct(private readonly ExecutorRuntimeLimits $limits)
    {
    }

    public function observe(ExecutorEvent $event): void
    {
        if ($this->limitFailure !== null) {
            return;
        }

        $historyEntry = $event->toArray();

        try {
            $encodedHistoryEntry = json_encode($historyEntry, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ExecutorProtocolException(
                'Failed to safely serialize an executor event for retained history.',
                eventKind: $event->kind->value,
                eventIdentifier: $event->eventIdentifier,
                previous: $exception,
            );
        }

        $historyEntryByteCount = strlen($encodedHistoryEntry);
        $eventLimitExceeded = count($this->entries) >= $this->limits->maximumHistoryEvents;
        $byteLimitExceeded = $this->encodedByteCount + $historyEntryByteCount > $this->limits->maximumHistoryBytes;

        if ($eventLimitExceeded) {
            $this->limitFailure = sprintf(
                'Workflow stream exceeded the retained history limit of %d events.',
                $this->limits->maximumHistoryEvents,
            );

            return;
        }

        if ($byteLimitExceeded) {
            $this->limitFailure = sprintf(
                'Workflow stream exceeded the retained history limit of %d bytes.',
                $this->limits->maximumHistoryBytes,
            );

            return;
        }

        $this->entries[] = $historyEntry;
        $this->encodedByteCount += $historyEntryByteCount;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function limitFailure(): ?string
    {
        return $this->limitFailure;
    }
}
