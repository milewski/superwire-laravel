<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use RuntimeException;
use Superwire\Laravel\Data\ExecutorDiagnostic;
use Superwire\Laravel\Enums\ExecutorEventKind;
use Throwable;

final class WorkflowExecutionException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?ExecutorDiagnostic $diagnostic = null,
        public readonly ?int $httpStatus = null,
        public readonly ?string $runIdentifier = null,
        public readonly ?ExecutorEventKind $eventKind = null,
        public readonly ?int $eventIdentifier = null,
        ?Throwable $previous = null,
    )
    {
        parent::__construct($message, previous: $previous);
    }
}
