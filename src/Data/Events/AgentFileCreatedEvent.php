<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class AgentFileCreatedEvent
{
    public function __construct(
        public string $filename,
        public string $purpose,
        public ?int $bytes = null,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            filename: $data[ 'filename' ],
            purpose: $data[ 'purpose' ],
            bytes: $data[ 'bytes' ] ?? null,
        );
    }

    public function toArray(): array
    {
        $data = [
            'filename' => $this->filename,
            'purpose' => $this->purpose,
        ];

        if ($this->bytes !== null) {
            $data[ 'bytes' ] = $this->bytes;
        }

        return $data;
    }
}
