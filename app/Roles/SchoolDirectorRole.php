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
 * Директор школы: обзор учеников, уроков и курсов своей школы (детализация — scoped-ролью на школу).
 */
final class SchoolDirectorRole extends BaseRole
{
    public function getLevel(): int
    {
        return 800;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return [
            AppGuard::permission(StudentPermission::ViewAny),
            AppGuard::permission(StudentPermission::View),
            AppGuard::permission(LessonPermission::ViewAny),
            AppGuard::permission(CoursePermission::ViewAny),
            AppGuard::permission(DashboardPermission::View),
        ];
    }
}
