<?php

declare(strict_types=1);

namespace Notifications\Database\Factories;

use Identity\Domain\Models\User;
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
            'user_id' => User::factory(),
            'category' => NotificationCategory::Grades,
            'channel' => NotificationChannel::InApp,
            'is_enabled' => true,
        ];
    }
}
