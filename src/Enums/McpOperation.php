<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum McpOperation: string
{
    case Call = 'call';
    case Read = 'read';
    case Render = 'render';
}
