<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Enums\Identity\MotivationType;
use App\Models\Identity\StudentProfile;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StudentProfile>
 */
class StudentProfileFactory extends Factory
{
    protected $model = StudentProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'school_id' => null,
            'region_id' => null,
            'grade' => fake()->numberBetween(1, 11),
            'psychotype_tags' => ['analytical', 'visual'],
            'motivation_type' => MotivationType::ProgressBars,
            'optimal_session_min' => 40,
            'peak_hours' => [16, 17, 18],
            'subject_affinity' => ['mathematics' => 0.8],
            'active_methodology_id' => null,
            'profile_confidence' => fake()->randomFloat(2, 0, 1),
            'total_sessions' => 0,
            'total_study_minutes' => 0,
            'streak_days' => 0,
            'last_session_at' => null,
        ];
    }
}
