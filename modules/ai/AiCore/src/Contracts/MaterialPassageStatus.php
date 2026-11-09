<?php

declare(strict_types=1);

namespace AiCore\Contracts;

enum MaterialPassageStatus: string
{
    case Available = 'available';
    case Missing = 'missing';
    case Unpublished = 'unpublished';
    case Withdrawn = 'withdrawn';
    case Stale = 'stale';
    case Denied = 'denied';
    case Empty = 'empty';
}
