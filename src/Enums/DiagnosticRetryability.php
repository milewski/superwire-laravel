<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum DiagnosticRetryability: string
{
    case Never = 'never';
    case Safe = 'safe';
    case AfterDelay = 'after_delay';
    case Unknown = 'unknown';
}
