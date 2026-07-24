<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use Throwable;
use UnexpectedValueException;

final class ExecutorProtocolException extends UnexpectedValueException
{
    public function __construct(
        string $message,
        public readonly ?string $eventKind = null,
        public readonly ?int $eventIdentifier = null,
        ?Throwable $previous = null,
    )
    {
        parent::__construct($message, previous: $previous);
    }
}
