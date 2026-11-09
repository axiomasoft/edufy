<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\SchoolEvent;

/** @extends Factory<SchoolEvent> */
final class SchoolEventFactory extends Factory
{
    protected $model = SchoolEvent::class;

    public function definition(): array
    {
        return ['school_id' => fake()->uuid(), 'title' => fake()->sentence(3), 'event_kind' => 'parent_meeting', 'date' => now()->toDateString(), 'organizer_id' => fake()->uuid(), 'status' => 'planned'];
    }
}
