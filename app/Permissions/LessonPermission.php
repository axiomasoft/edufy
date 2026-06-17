<?php

declare(strict_types=1);

namespace App\Permissions;

use AzGuard\Attributes\RoleOnly;
use AzGuard\Permissions\InteractsWithPanel;

/**
 * Права на уроки (панель app). RoleOnly — выдаются только через роль, не прямым грантом.
 */
enum LessonPermission: string
{
    use InteractsWithPanel;

    case ViewAny = 'lessons.view_any';
    case View = 'lessons.view';
    case Start = 'lessons.start';

    #[RoleOnly]
    case Create = 'lessons.create';

    #[RoleOnly]
    case Update = 'lessons.update';

    #[RoleOnly]
    case Delete = 'lessons.delete';
}
