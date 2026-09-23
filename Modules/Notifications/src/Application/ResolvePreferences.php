<?php

declare(strict_types=1);

namespace Notifications\Application;

use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Models\NotificationPreference;

final class ResolvePreferences implements PreferenceResolver
{
    public function resolve(string $recipientId, NotificationCategory $category): array
    {
        $preferences = NotificationPreference::query()
            ->where(column: 'user_id', operator: '=', value: $recipientId)
            ->where(column: 'category', operator: '=', value: $category->value)
            ->get()
            ->keyBy('channel');

        $channels = [];

        foreach (NotificationChannel::cases() as $channel) {
            $preference = $preferences->get($channel->value);

            if ($preference === null || $preference->is_enabled) {
                $channels[] = $channel;
            }
        }

        if ($category === NotificationCategory::Crisis && ! in_array(NotificationChannel::InApp, $channels, true)) {
            $channels[] = NotificationChannel::InApp;
        }

        return array_values($channels);
    }
}
