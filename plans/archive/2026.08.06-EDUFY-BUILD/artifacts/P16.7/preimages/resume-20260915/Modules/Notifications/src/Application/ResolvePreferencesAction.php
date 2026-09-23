<?php

declare(strict_types=1);

namespace Notifications\Application;

use Identity\Domain\Models\User;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\NotificationPreference;

final class ResolvePreferencesAction implements PreferenceResolver
{
    public function resolve(User $user, NotificationCategory $category): array
    {
        $preferences = NotificationPreference::query()
            ->where(column: 'user_id', operator: '=', value: $user->id)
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

        return $channels;
    }
}
