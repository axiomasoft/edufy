<?php

declare(strict_types=1);

namespace Edufy\Sdk\Settings;

interface ModuleSettingsContributor
{
    /** @return list<SettingDefinition> */
    public function settings(): array;
}
