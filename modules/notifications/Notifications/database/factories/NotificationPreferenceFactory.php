<?php

declare(strict_types=1);

namespace Notifications\Database\Factories;

use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Factories\Factory;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\NotificationPreference;

/** @extends Factory<NotificationPreference> */
final class NotificationPreferenceFactory extends Factory
{
    protected $model = NotificationPreference::class;

    public function definition(): array
    {
        return [
            'user_id' => (string) Str::uuid7(),
            'category' => NotificationCategory::Grades,
            'channel' => NotificationChannel::InApp,
            'is_enabled' => true,
        ];
    }
}
