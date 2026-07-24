<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class WorkflowCancelledEvent
{
    public function __construct(public ?int $durationMs = null)
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(durationMs: $data[ 'duration_ms' ] ?? null);
    }

    public function toArray(): array
    {
        return $this->durationMs === null ? [] : [ 'duration_ms' => $this->durationMs ];
    }
}
