<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class McpToolValidationStartedEvent
{
    /**
     * @param list<string> $argumentNames
     */
    public function __construct(
        public string $toolName,
        public array $argumentNames,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            toolName: $data[ 'tool_name' ],
            argumentNames: $data[ 'argument_names' ],
        );
    }

    public function toArray(): array
    {
        return [
            'tool_name' => $this->toolName,
            'argument_names' => $this->argumentNames,
        ];
    }
}
