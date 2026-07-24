<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum ExecutorDiagnosticSubjectKind: string
{
    case Workflow = 'workflow';
    case Agent = 'agent';
    case Provider = 'provider';
    case Tool = 'tool';
    case Mcp = 'mcp';
    case Cache = 'cache';
    case Stream = 'stream';
    case Event = 'event';
}
