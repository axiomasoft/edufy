<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Models\Identity\StudentEnrollment;
use App\Models\Organization\SchoolClass;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StudentEnrollment>
 */
class StudentEnrollmentFactory extends Factory
{
    protected $model = StudentEnrollment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'class_id' => SchoolClass::factory(),
            'enrolled_at' => now()->subMonths(3),
            'left_at' => null,
            'is_active' => true,
        ];
    }
}
