<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Registry\Contracts\PermissionCatalogBuilder;
use AzGuard\Registry\Definitions\SimplePermissionDefinition;
use Override;

final readonly class ApiCapabilityCatalogBuilder implements PermissionCatalogBuilder
{
    private const string PANEL_ID = 'api';

    #[Override]
    public function build(string $panelId): array
    {
        $capabilities = config(key: 'az-guard.api_capabilities', default: []);
        if (! is_array($capabilities)) {
            return [];
        }

        $definitions = [];
        foreach ($capabilities as $slug) {
            if (! is_string($slug) || $slug === '') {
                continue;
            }

            $definitions[] = new SimplePermissionDefinition(
                key: $slug,
                panelId: $panelId,
            );
        }

        return $definitions;
    }

    #[Override]
    public function supports(string $panelId): bool
    {
        return $panelId === self::PANEL_ID;
    }
}
