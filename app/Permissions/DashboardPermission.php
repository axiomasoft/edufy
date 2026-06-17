<?php

declare(strict_types=1);

namespace App\Permissions;

use AzGuard\Permissions\InteractsWithPanel;

/**
 * Право на просмотр дашборда (прогресс/цели/уроки). Своё содержимое определяется ролью.
 */
enum DashboardPermission: string
{
    use InteractsWithPanel;

    case View = 'dashboard.view';
}
