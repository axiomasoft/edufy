<?php

declare(strict_types=1);

namespace App\Enums\Program;

/**
 * Режим наследования региональной программы от родительской: extend — добавляет к
 * унаследованному, replace — замещает унаследованное.
 */
enum ProgramOverrideMode: string
{
    case Extend = 'extend';
    case Replace = 'replace';
}
