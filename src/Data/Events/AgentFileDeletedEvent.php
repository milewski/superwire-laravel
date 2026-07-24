<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class AgentFileDeletedEvent
{
    public function __construct(
        public string $filename,
        public string $purpose,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            filename: $data[ 'filename' ],
            purpose: $data[ 'purpose' ],
        );
    }

    public function toArray(): array
    {
        return [
            'filename' => $this->filename,
            'purpose' => $this->purpose,
        ];
    }
}
