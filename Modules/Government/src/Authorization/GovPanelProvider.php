<?php

declare(strict_types=1);

namespace Government\Authorization;

use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelProvider;

final class GovPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('gov')
            ->label('Министерский контур')
            ->permissionEnums([GovPermission::class])
            ->roleClasses([MinistryOfficialRole::class]);
    }
}
