<?php

declare(strict_types=1);

namespace App\Guards;

use App\Permissions\ContentPermission;
use App\Permissions\CoursePermission;
use App\Permissions\DashboardPermission;
use App\Permissions\LessonPermission;
use App\Permissions\StudentPermission;
use App\Permissions\TutoringPermission;
use App\Roles\MinistryOfficerRole;
use App\Roles\ParentRole;
use App\Roles\SchoolDirectorRole;
use App\Roles\StudentRole;
use App\Roles\SuperAdminRole;
use App\Roles\TeacherRole;
use App\Roles\TutorAdminRole;
use AzGuard\PanelProvider;
use AzGuard\Support\Panel;

/**
 * Панель app — основная: ученик, родитель, учитель, директор, министерство, tutor_admin.
 * Регистрирует каталог прав (permissionEnums) и роли (roleClasses → guard:sync-roles).
 */
final class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('app')
            ->label('Edufy')
            ->path('app')
            ->permissionEnums([
                LessonPermission::class,
                CoursePermission::class,
                StudentPermission::class,
                TutoringPermission::class,
                DashboardPermission::class,
                ContentPermission::class,
            ])
            ->roleClasses([
                SuperAdminRole::class,
                MinistryOfficerRole::class,
                SchoolDirectorRole::class,
                TutorAdminRole::class,
                TeacherRole::class,
                ParentRole::class,
                StudentRole::class,
            ]);
    }
}
