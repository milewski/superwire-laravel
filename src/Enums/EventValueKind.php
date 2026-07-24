<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum EventValueKind: string
{
    case Null = 'null';
    case Boolean = 'boolean';
    case Number = 'number';
    case String = 'string';
    case Array = 'array';
    case Object = 'object';
}
