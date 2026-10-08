<?php

declare(strict_types=1);

namespace Notifications\Application;

use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Models\NotificationPreference;

final class ResolvePreferences implements PreferenceResolver
{
    public function resolve(string $recipientId, NotificationCategory|CategoryKey $category): array
    {
        $definition = app(CategoryRegistry::class)->definition(category: $category);
        $preferences = NotificationPreference::query()
            ->where(column: 'user_id', operator: '=', value: $recipientId)
            ->where(column: 'category', operator: '=', value: $category->value)
            ->get()
            ->keyBy('channel');

        $channels = [];

        foreach ($definition->allowedChannels as $channel) {
            $preference = $preferences->get($channel->value);

            if ($preference === null ? $definition->defaultEnabled : $preference->is_enabled) {
                $channels[] = $channel;
            }
        }

        if ($definition->isCrisisFloor && ! in_array(NotificationChannel::InApp, $channels, true)) {
            $channels[] = NotificationChannel::InApp;
        }

        return $channels;
    }
}
