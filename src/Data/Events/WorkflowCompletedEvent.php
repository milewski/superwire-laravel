<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class WorkflowCompletedEvent
{
    public function __construct(
        public mixed $output,
        public int $durationMs,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            output: $data[ 'output' ],
            durationMs: $data[ 'duration_ms' ],
        );
    }

    public function toArray(): array
    {
        return [
            'output' => $this->output,
            'duration_ms' => $this->durationMs,
        ];
    }
}
