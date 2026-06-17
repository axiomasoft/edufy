<?php

declare(strict_types=1);

namespace App\Permissions;

use AzGuard\Attributes\RoleOnly;
use AzGuard\Permissions\InteractsWithPanel;

/**
 * Права репетиторского режима: родитель записывает ученика и ставит цели; tutor_admin
 * управляет сервисом.
 */
enum TutoringPermission: string
{
    use InteractsWithPanel;

    case Enroll = 'tutoring.enroll';
    case ManageGoals = 'tutoring.manage_goals';

    #[RoleOnly]
    case Manage = 'tutoring.manage';
}
