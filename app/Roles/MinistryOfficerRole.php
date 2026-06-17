<?php

declare(strict_types=1);

namespace App\Roles;

use App\Guards\AppGuard;
use App\Permissions\ContentPermission;
use App\Permissions\CoursePermission;
use App\Permissions\DashboardPermission;
use App\Permissions\StudentPermission;
use AzGuard\Roles\BaseRole;

/**
 * Сотрудник министерства: управляет учебным контентом и видит аналитику.
 */
final class MinistryOfficerRole extends BaseRole
{
    public function getLevel(): int
    {
        return 900;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return [
            AppGuard::permission(ContentPermission::Manage),
            AppGuard::permission(StudentPermission::ViewAny),
            AppGuard::permission(CoursePermission::ViewAny),
            AppGuard::permission(DashboardPermission::View),
        ];
    }
}
