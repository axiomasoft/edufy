<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\SchoolEventParticipant;

/** @extends Factory<SchoolEventParticipant> */
final class SchoolEventParticipantFactory extends Factory
{
    protected $model = SchoolEventParticipant::class;

    public function definition(): array
    {
        return ['event_id' => fake()->uuid(), 'user_id' => fake()->uuid(), 'participant_role' => 'guest', 'status' => 'invited'];
    }
}
