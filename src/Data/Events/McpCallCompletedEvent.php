<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

use Superwire\Laravel\Enums\EventValueKind;
use Superwire\Laravel\Enums\McpOperation;

final readonly class McpCallCompletedEvent
{
    /**
     * @param list<string> $argumentNames
     */
    public function __construct(
        public McpOperation $operation,
        public string $targetName,
        public string $serverName,
        public string $itemName,
        public array $argumentNames,
        public EventValueKind $resultKind,
        public ?int $itemCount,
        public int $durationMs,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            operation: McpOperation::from($data[ 'operation' ]),
            targetName: $data[ 'target_name' ],
            serverName: $data[ 'server_name' ],
            itemName: $data[ 'item_name' ],
            argumentNames: $data[ 'argument_names' ],
            resultKind: EventValueKind::from($data[ 'result_kind' ]),
            itemCount: $data[ 'item_count' ] ?? null,
            durationMs: $data[ 'duration_ms' ],
        );
    }

    public function toArray(): array
    {
        $data = [
            'operation' => $this->operation->value,
            'target_name' => $this->targetName,
            'server_name' => $this->serverName,
            'item_name' => $this->itemName,
            'argument_names' => $this->argumentNames,
            'result_kind' => $this->resultKind->value,
            'duration_ms' => $this->durationMs,
        ];

        if ($this->itemCount !== null) {
            $data[ 'item_count' ] = $this->itemCount;
        }

        return $data;
    }
}
