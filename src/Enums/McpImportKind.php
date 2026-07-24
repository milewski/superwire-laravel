<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum McpImportKind: string
{
    case Prompt = 'prompt';
    case Resource = 'resource';
}
