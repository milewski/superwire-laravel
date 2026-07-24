<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

use Superwire\Laravel\Enums\EventValueKind;

final readonly class AgentCompletedEvent
{
    public function __construct(
        public EventValueKind $resultKind,
        public ?int $itemCount,
        public int $durationMs,
        public bool $cacheHit,
        public ?int $iterationIndex = null,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            resultKind: EventValueKind::from($data[ 'result_kind' ]),
            itemCount: $data[ 'item_count' ] ?? null,
            durationMs: $data[ 'duration_ms' ],
            cacheHit: $data[ 'cache_hit' ],
            iterationIndex: $data[ 'iteration_index' ] ?? null,
        );
    }

    public function toArray(): array
    {
        $data = [
            'result_kind' => $this->resultKind->value,
            'duration_ms' => $this->durationMs,
            'cache_hit' => $this->cacheHit,
        ];

        if ($this->itemCount !== null) {
            $data[ 'item_count' ] = $this->itemCount;
        }

        if ($this->iterationIndex !== null) {
            $data[ 'iteration_index' ] = $this->iterationIndex;
        }

        return $data;
    }
}
