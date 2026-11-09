<?php

declare(strict_types=1);

namespace Platform\Application\Settings;

interface SettingsCatalogCompatibility
{
    /** @param list<array<string, mixed>> $entries */
    public function assertCompatible(array $entries): void;
}
