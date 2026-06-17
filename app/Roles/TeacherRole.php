<?php

declare(strict_types=1);

namespace App\Roles;

use App\Guards\AppGuard;
use App\Permissions\CoursePermission;
use App\Permissions\DashboardPermission;
use App\Permissions\LessonPermission;
use App\Permissions\StudentPermission;
use AzGuard\Roles\BaseRole;

/**
 * Учитель: ведёт уроки, видит своих учеников (детализация — scoped-ролью на школу/класс).
 */
final class TeacherRole extends BaseRole
{
    public function getLevel(): int
    {
        return 500;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return [
            AppGuard::permission(LessonPermission::ViewAny),
            AppGuard::permission(LessonPermission::View),
            AppGuard::permission(LessonPermission::Create),
            AppGuard::permission(LessonPermission::Update),
            AppGuard::permission(LessonPermission::Start),
            AppGuard::permission(StudentPermission::ViewAny),
            AppGuard::permission(StudentPermission::View),
            AppGuard::permission(CoursePermission::View),
            AppGuard::permission(DashboardPermission::View),
        ];
    }
}
