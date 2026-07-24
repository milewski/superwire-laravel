<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

final readonly class WorkflowValidationResult
{
    public function __construct(
        public bool $valid,
        public ?string $details,
        public array $context,
    )
    {
    }
}
