<?php

declare(strict_types=1);

namespace Edufy\Kernel\Settings;

/** Owners register carrier callbacks without constructing a tenant-scoped resolver during boot. */
interface SettingsScopeRegistrar
{
    public function registerScope(string $level, callable $authorize): void;

    public function registerParents(string $level, callable $parents): void;
}
