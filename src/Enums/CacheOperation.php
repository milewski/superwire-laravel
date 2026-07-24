<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum CacheOperation: string
{
    case Connect = 'connect';
    case Read = 'read';
    case Write = 'write';
    case Purge = 'purge';
}
