<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class WorkflowFailedEvent
{
    public function __construct(
        public string $message,
        public ?int $durationMs = null,
    )
    {
    }

    public static function fromArray(string $message, array $data): self
    {
        return new self(
            message: $message,
            durationMs: $data[ 'duration_ms' ] ?? null,
        );
    }

    public function toArray(): array
    {
        if ($this->durationMs === null) {
            return [];
        }

        return [
            'duration_ms' => $this->durationMs,
        ];
    }
}
