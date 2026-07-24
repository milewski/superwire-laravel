<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data\Events;

final readonly class ProviderAttemptEvent
{
    public function __construct(
        public string $providerName,
        public string $modelName,
        public int $attempt,
        public int $totalAttempts,
        public ?int $durationMs = null,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            providerName: $data[ 'provider_name' ],
            modelName: $data[ 'model_name' ],
            attempt: $data[ 'attempt' ],
            totalAttempts: $data[ 'total_attempts' ],
            durationMs: $data[ 'duration_ms' ] ?? null,
        );
    }

    public function toArray(): array
    {
        $data = [
            'provider_name' => $this->providerName,
            'model_name' => $this->modelName,
            'attempt' => $this->attempt,
            'total_attempts' => $this->totalAttempts,
        ];

        if ($this->durationMs !== null) {
            $data[ 'duration_ms' ] = $this->durationMs;
        }

        return $data;
    }
}
