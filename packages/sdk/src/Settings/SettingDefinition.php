<?php

declare(strict_types=1);

namespace Edufy\Sdk\Settings;

final readonly class SettingDefinition
{
    public function __construct(
        public string $key,
        public string $type,
        public mixed $defaultValue,
        public SettingsScopeLevel $maxOverrideLevel = SettingsScopeLevel::Organization,
    ) {}
}
