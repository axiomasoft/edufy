<?php

declare(strict_types=1);

namespace App\Permissions;

use AzGuard\Permissions\InteractsWithPanel;

/**
 * Права на просмотр учеников (учитель/директор/министерство). Доступ к конкретному ученику
 * дополнительно сужается scoped-ролями (школа/класс) и связью родитель-ученик.
 */
enum StudentPermission: string
{
    use InteractsWithPanel;

    case ViewAny = 'students.view_any';
    case View = 'students.view';
}
