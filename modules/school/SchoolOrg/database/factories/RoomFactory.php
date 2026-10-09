<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<Room> */
final class RoomFactory extends Factory
{
    protected $model = Room::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'building_id' => null, 'name' => fake()->bothify('Room ###'), 'room_type' => 'classroom', 'capacity' => 30, 'floor' => 1, 'equipment' => null, 'is_active' => true];
    }
}
