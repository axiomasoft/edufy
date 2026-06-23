<?php

declare(strict_types=1);

namespace App\Roles;

use App\Guards\AppGuard;
use App\Permissions\DashboardPermission;
use App\Permissions\StudentPermission;
use App\Permissions\TutoringPermission;
use AzGuard\Roles\BaseRole;

/**
 * Родитель: записывает ребёнка в репетиторство, ставит цели, видит дашборд и прогресс ребёнка
 * (доступ к конкретному ученику — через связь parent_links).
 */
final class ParentRole extends BaseRole
{
    public function getLevel(): int
    {
        return 300;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return [
            AppGuard::permission(TutoringPermission::Enroll),
            AppGuard::permission(TutoringPermission::ManageGoals),
            AppGuard::permission(StudentPermission::View),
            AppGuard::permission(StudentPermission::Create),
            AppGuard::permission(DashboardPermission::View),
        ];
    }
}
