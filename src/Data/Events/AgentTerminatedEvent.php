<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class AgentTerminatedEvent
{
    public function __construct(
        public int $durationMs,
        public ?int $iterationIndex = null,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            durationMs: $data[ 'duration_ms' ],
            iterationIndex: $data[ 'iteration_index' ] ?? null,
        );
    }

    public function toArray(): array
    {
        $data = [ 'duration_ms' => $this->durationMs ];

        if ($this->iterationIndex !== null) {
            $data[ 'iteration_index' ] = $this->iterationIndex;
        }

        return $data;
    }
}
