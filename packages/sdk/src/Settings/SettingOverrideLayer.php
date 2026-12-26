<?php

declare(strict_types=1);

namespace Edufy\Sdk\Settings;

final readonly class SettingOverrideLayer
{
    public function __construct(
        public SettingsScopeLevel $level,
        public mixed $value,
        public bool $lockedByParent = false,
    ) {}
}
