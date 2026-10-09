<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Policy;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Application\Ports\Platform\SettingsPort;

final readonly class ChannelAllowlist
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    public function allows(NotificationCategory|CategoryKey $category, NotificationChannel $channel, ?string $schoolId): bool
    {
        $definition = app(CategoryRegistry::class)->definition(category: $category);
        if (! in_array($channel, $definition->allowedChannels, true)) {
            return false;
        }
        if ($definition->isCrisisFloor && $channel === NotificationChannel::InApp) {
            return true;
        }
        NotificationsAdmission::require('notifications.settings.channel');
        $scopeIds = $schoolId === null ? [] : ['school' => $schoolId];
        $allowlist = NotificationsAdmission::resolve($this->settings, \Notifications\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'ntf.channel_allowlist', scopeIds: $scopeIds);

        if (! is_array($allowlist) || ! isset($allowlist[$category->value]) || ! is_array($allowlist[$category->value])) {
            return in_array($channel, $definition->allowedChannels, true);
        }

        return in_array($channel->value, $allowlist[$category->value], true);
    }
}
