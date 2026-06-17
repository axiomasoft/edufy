<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Models\Identity\SchoolStaff;
use App\Models\Organization\School;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolStaff>
 */
class SchoolStaffFactory extends Factory
{
    protected $model = SchoolStaff::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'school_id' => School::factory(),
            'position' => 'Учитель математики',
            'hired_at' => now()->subYear(),
            'fired_at' => null,
            'is_active' => true,
        ];
    }
}
