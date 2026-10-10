<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use Identity\Domain\Models\User;

/** Admin panel scoped to the two identity-local permissions already named by this module. */
final class IdentityAdminPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'admin';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->for(User::class)
            ->default()
            ->permissions([new PlatformAdminGrantSource])
            ->roles([PlatformAdminRole::class]);
    }
}
