<?php

declare(strict_types=1);

namespace Clubs\Database\Factories;

use Clubs\Domain\Models\ClubStaff;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClubStaff> */
final class ClubStaffFactory extends Factory
{
    protected $model = ClubStaff::class;

    public function definition(): array
    {
        return ['role' => 'leader', 'is_active' => true];
    }
}
