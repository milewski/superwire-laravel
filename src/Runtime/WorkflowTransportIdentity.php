<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use InvalidArgumentException;

final readonly class WorkflowTransportIdentity
{
    public function __construct(
        public string $runIdentifier,
        public int $terminalEventIdentifier,
    )
    {
        if (trim($this->runIdentifier) === '') {
            throw new InvalidArgumentException('Workflow transport run identifier must not be blank.');
        }

        if ($this->terminalEventIdentifier < 1) {
            throw new InvalidArgumentException('Workflow transport terminal event identifier must be positive.');
        }
    }
}
