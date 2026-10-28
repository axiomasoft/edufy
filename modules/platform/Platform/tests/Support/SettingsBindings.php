<?php

declare(strict_types=1);

namespace Platform\Tests\Support;

use Platform\Infrastructure\Settings\CachedSettingsRepository;

/**
 * SettingsCatalog resolves CachedSettingsRepository in its own Application namespace.
 * The class lives in Infrastructure. This binds the stale name for tests; product code stays unchanged.
 */
function bindMovedSettingsRepository(): void
{
    $stale = 'Platform\\Application\\Settings\\CachedSettingsRepository';
    if (! app()->bound($stale)) {
        app()->bind($stale, CachedSettingsRepository::class);
    }
}
