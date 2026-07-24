<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class CacheDegradedEvent
{
    public static function fromArray(array $data): self
    {
        return new self();
    }

    public function toArray(): array
    {
        return [];
    }
}
