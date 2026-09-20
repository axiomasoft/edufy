<?php

declare(strict_types=1);

namespace Clubs\Database\Factories;

use Clubs\Domain\Models\Club;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Club> */
final class ClubFactory extends Factory
{
    protected $model = Club::class;

    public function definition(): array
    {
        return ['school_id' => null, 'name' => fake()->words(3, true), 'club_kind' => 'sport', 'is_paid' => false, 'is_active' => true];
    }
}
