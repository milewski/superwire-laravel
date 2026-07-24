<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

use Superwire\Laravel\Enums\EventValueKind;

final readonly class ContextCompactionCompletedEvent
{
    public function __construct(
        public EventValueKind $resultKind,
        public ?int $itemCount,
        public int $durationMs,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            resultKind: EventValueKind::from($data[ 'result_kind' ]),
            itemCount: $data[ 'item_count' ] ?? null,
            durationMs: $data[ 'duration_ms' ],
        );
    }

    public function toArray(): array
    {
        $data = [
            'result_kind' => $this->resultKind->value,
            'duration_ms' => $this->durationMs,
        ];

        if ($this->itemCount !== null) {
            $data[ 'item_count' ] = $this->itemCount;
        }

        return $data;
    }
}
