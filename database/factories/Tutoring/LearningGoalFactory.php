<?php

declare(strict_types=1);

namespace Database\Factories\Tutoring;

use App\Enums\Tutoring\GoalPriority;
use App\Enums\Tutoring\GoalSource;
use App\Enums\Tutoring\GoalStatus;
use App\Enums\Tutoring\GoalTargetMetric;
use App\Models\Tutoring\LearningGoal;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LearningGoal>
 */
class LearningGoalFactory extends Factory
{
    protected $model = LearningGoal::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'tutor_student_id' => null,
            'course_id' => null,
            'discipline_id' => null,
            'created_by' => null,
            'source' => GoalSource::Parent,
            'title' => fake()->sentence(4),
            'description' => fake()->paragraph(),
            'weak_topics' => ['discriminant'],
            'priority' => GoalPriority::High,
            'target_metric' => GoalTargetMetric::Mastery,
            'target_value' => 85,
            'current_value' => 50,
            'progress_percent' => 0,
            'status' => GoalStatus::Active,
            'due_at' => now()->addMonths(2),
            'completed_at' => null,
        ];
    }
}
