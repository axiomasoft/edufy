<?php

declare(strict_types=1);

namespace Edufy\Sdk\Access;

enum FieldAccessMode: string
{
    case Hidden = 'hidden';
    case ReadOnly = 'read_only';
    case ReadWrite = 'read_write';
}
