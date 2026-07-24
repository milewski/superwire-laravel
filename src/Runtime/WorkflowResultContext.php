<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;
use JsonSerializable;

final readonly class WorkflowResultContext implements Arrayable, JsonSerializable
{
    public function __construct(
        public int $inputCount = 0,
        public bool $cacheKeyProvided = false,
        public int $retainedHistoryEventCount = 0,
    )
    {
        if ($this->inputCount < 0 || $this->retainedHistoryEventCount < 0) {
            throw new InvalidArgumentException('Workflow result metadata counts must be non-negative.');
        }
    }

    public function toArray(): array
    {
        return [
            'input_count' => $this->inputCount,
            'cache_key_provided' => $this->cacheKeyProvided,
            'retained_history_event_count' => $this->retainedHistoryEventCount,
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
