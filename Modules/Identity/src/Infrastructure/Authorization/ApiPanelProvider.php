<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\AzGuardManager;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelProvider;

final class ApiPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('api')->label('Интеграции')->roleClasses([]);
    }

    protected function registerCustomCatalogBuilders(Panel $panel): void
    {
        $abstract = 'azguard.catalog_builder.'.$panel->getId().'.api_capabilities';
        $this->app->instance($abstract, new ApiCapabilityCatalogBuilder);
        $this->app->tag([$abstract], AzGuardManager::CATALOG_BUILDERS_TAG);
    }
}
