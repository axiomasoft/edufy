<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelProvider;

final class ApiPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('api')->label('Интеграции')->roleClasses([]);
    }
}
