<?php

declare(strict_types=1);

namespace Files\Contracts;

enum ConditionalWriteResult: string
{
    case Stored = 'stored';
    case AlreadyExists412 = 'already_exists_412';
    case Conflict409 = 'conflict_409';
}
