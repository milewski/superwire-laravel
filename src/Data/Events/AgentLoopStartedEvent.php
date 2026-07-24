<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class AgentLoopStartedEvent
{
    /**
     * @param list<string> $bindingNames
     */
    public function __construct(
        public int $iterationCount,
        public array $bindingNames,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            iterationCount: $data[ 'iteration_count' ],
            bindingNames: $data[ 'binding_names' ],
        );
    }

    public function toArray(): array
    {
        return [
            'iteration_count' => $this->iterationCount,
            'binding_names' => $this->bindingNames,
        ];
    }
}
