<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum DiagnosticSeverity: string
{
    case Warning = 'warning';
    case Error = 'error';
}
