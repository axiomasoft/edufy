<?php

declare(strict_types=1);

namespace App\Roles;

use App\Guards\AppGuard;
use App\Permissions\CoursePermission;
use App\Permissions\DashboardPermission;
use App\Permissions\LessonPermission;
use App\Permissions\TutoringPermission;
use AzGuard\Roles\BaseRole;

/**
 * Администратор репетиторского сервиса: управляет репетиторством и платформенными курсами.
 */
final class TutorAdminRole extends BaseRole
{
    public function getLevel(): int
    {
        return 700;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return [
            AppGuard::permission(TutoringPermission::Manage),
            AppGuard::permission(CoursePermission::ViewAny),
            AppGuard::permission(CoursePermission::Create),
            AppGuard::permission(CoursePermission::Update),
            AppGuard::permission(CoursePermission::Publish),
            AppGuard::permission(LessonPermission::ViewAny),
            AppGuard::permission(DashboardPermission::View),
        ];
    }
}
