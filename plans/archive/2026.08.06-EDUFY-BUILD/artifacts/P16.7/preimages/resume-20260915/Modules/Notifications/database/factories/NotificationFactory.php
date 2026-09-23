<?php

declare(strict_types=1);

namespace Notifications\Database\Factories;

use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Models\Notification;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<Notification> */
final class NotificationFactory extends Factory
{
    protected $model = Notification::class;

    public function definition(): array
    {
        $user = User::factory();

        return [
            'school_id' => School::factory(),
            'type' => NotificationCategory::Grades->value,
            'notifiable_type' => User::class,
            'notifiable_id' => $user,
            'data' => ['message' => fake()->sentence()],
            'category' => NotificationCategory::Grades,
        ];
    }
}
