<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Policy;

use InvalidArgumentException;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Enums\NotificationChannel;
use Platform\Contracts\SettingsPort;

final readonly class ChannelAllowlist
{
    public function __construct(private SettingsPort $settings) {}

    public function allows(NotificationCategory $category, NotificationChannel $channel, ?string $schoolId): bool
    {
        $scopeIds = $schoolId === null ? [] : ['school' => $schoolId];
        $allowlist = $this->settings->resolve(key: 'ntf.channel_allowlist', scopeIds: $scopeIds);

        if (! is_array($allowlist) || ! isset($allowlist[$category->value]) || ! is_array($allowlist[$category->value])) {
            throw new InvalidArgumentException("Не задан allowlist для категории {$category->value}.");
        }

        return in_array($channel->value, $allowlist[$category->value], true);
    }
}
