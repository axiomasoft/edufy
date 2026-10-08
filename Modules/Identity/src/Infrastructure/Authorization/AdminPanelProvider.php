<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelProvider;

final class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('admin')->label('Платформа')->permissionEnums([AdminPermission::class])->roleClasses([PlatformAdminRole::class]);
    }
}
