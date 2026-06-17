<?php

declare(strict_types=1);

namespace Database\Factories\Tutoring;

use App\Enums\Tutoring\LearningMode;
use App\Models\Tutoring\TutoringRegistration;
use App\Models\Tutoring\TutorStudent;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TutorStudent>
 */
class TutorStudentFactory extends Factory
{
    protected $model = TutorStudent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'registration_id' => TutoringRegistration::factory(),
            'student_id' => User::factory(),
            'discipline_id' => null,
            'learning_mode' => LearningMode::Textbook,
            'material_id' => null,
            'course_id' => null,
            'grade' => fake()->numberBetween(1, 11),
            'weak_topics' => ['discriminant'],
            'primary_goal_id' => null,
            'is_active' => true,
        ];
    }
}
