<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelProvider;

final class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('app')->label('Школьная панель')->permissionEnums([ContingentPermission::class])->roleClasses([StudentRole::class, ParentRole::class, TeacherRole::class, SchoolAdminRole::class, DirectorRole::class, MethodistRole::class, SecretaryRole::class, HomeroomTeacherRole::class]);
    }
}
