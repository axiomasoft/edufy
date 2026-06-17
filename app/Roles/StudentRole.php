<?php

declare(strict_types=1);

namespace App\Roles;

use App\Guards\AppGuard;
use App\Permissions\CoursePermission;
use App\Permissions\DashboardPermission;
use App\Permissions\LessonPermission;
use AzGuard\Roles\BaseRole;

/**
 * Ученик: проходит уроки и курсы, видит свой дашборд.
 */
final class StudentRole extends BaseRole
{
    public function getLevel(): int
    {
        return 100;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return [
            AppGuard::permission(LessonPermission::View),
            AppGuard::permission(LessonPermission::Start),
            AppGuard::permission(CoursePermission::View),
            AppGuard::permission(DashboardPermission::View),
        ];
    }
}
