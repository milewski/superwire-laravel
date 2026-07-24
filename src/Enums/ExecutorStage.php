<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum ExecutorStage: string
{
    case Planning = 'planning';
    case Input = 'input';
    case Secrets = 'secrets';
    case Agent = 'agent';
    case Model = 'model';
    case Tool = 'tool';
    case Mcp = 'mcp';
    case Cache = 'cache';
    case Output = 'output';
    case Stream = 'stream';
    case Cancellation = 'cancellation';
    case Internal = 'internal';
}
