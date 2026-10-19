<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle\Concerns;

use AiCore\Application\Ports\Platform\SettingsPort;

trait ReadsPlatformRetentionFloor
{
    abstract public function settingKey(): string;

    protected function floorDays(SettingsPort $settings): int
    {
        $value = $settings->resolve(key: $this->settingKey());

        return is_int($value) && $value > 0 ? $value : 0;
    }
}
