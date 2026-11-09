<?php

declare(strict_types=1);

namespace Social\Contracts;

enum PostPublicationStatus: string
{
    case Pending = 'pending';
    case Published = 'published';
    case Hidden = 'hidden';
}
