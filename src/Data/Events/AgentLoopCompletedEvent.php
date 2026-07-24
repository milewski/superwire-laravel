<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

use Superwire\Laravel\Enums\EventValueKind;

final readonly class AgentLoopCompletedEvent
{
    public function __construct(
        public EventValueKind $resultKind,
        public int $itemCount,
        public int $durationMs,
        public int $iterationCount,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            resultKind: EventValueKind::from($data[ 'result_kind' ]),
            itemCount: $data[ 'item_count' ],
            durationMs: $data[ 'duration_ms' ],
            iterationCount: $data[ 'iteration_count' ],
        );
    }

    public function toArray(): array
    {
        return [
            'result_kind' => $this->resultKind->value,
            'item_count' => $this->itemCount,
            'duration_ms' => $this->durationMs,
            'iteration_count' => $this->iterationCount,
        ];
    }
}
