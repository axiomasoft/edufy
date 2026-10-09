<?php

declare(strict_types=1);

namespace Notifications\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Notifications\Contracts\NotificationCategory;
use Notifications\Domain\Models\Notification;

/** @extends Factory<Notification> */
final class NotificationFactory extends Factory
{
    protected $model = Notification::class;

    public function definition(): array
    {
        $user = (string) Str::uuid7();

        return [
            'school_id' => (string) Str::uuid7(),
            'type' => NotificationCategory::Grades->value,
            'notifiable_type' => 'Identity\\Domain\\Models\\User',
            'notifiable_id' => $user,
            'data' => ['message' => fake()->sentence()],
            'category' => NotificationCategory::Grades,
        ];
    }
}
