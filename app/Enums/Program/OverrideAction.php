<?php

declare(strict_types=1);

namespace App\Enums\Program;

/**
 * Действие переопределения в региональной программе: добавить сущность, отключить
 * унаследованную или заменить на другую.
 */
enum OverrideAction: string
{
    case Add = 'add';
    case Disable = 'disable';
    case Replace = 'replace';
}
