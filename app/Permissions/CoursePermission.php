<?php

declare(strict_types=1);

namespace App\Permissions;

use AzGuard\Attributes\RoleOnly;
use AzGuard\Permissions\InteractsWithPanel;

/**
 * Права на платформенные курсы (панель app).
 */
enum CoursePermission: string
{
    use InteractsWithPanel;

    case ViewAny = 'courses.view_any';
    case View = 'courses.view';

    #[RoleOnly]
    case Create = 'courses.create';

    #[RoleOnly]
    case Update = 'courses.update';

    #[RoleOnly]
    case Publish = 'courses.publish';
}
