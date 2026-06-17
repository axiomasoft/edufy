<?php

declare(strict_types=1);

namespace Database\Factories\Analytics;

use App\Enums\Analytics\DashboardType;
use App\Models\Analytics\ParentDashboard;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ParentDashboard>
 */
class ParentDashboardFactory extends Factory
{
    protected $model = ParentDashboard::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'parent_id' => User::factory(),
            'student_id' => User::factory(),
            'dashboard_type' => DashboardType::Combined,
            'last_lesson_at' => null,
            'next_lesson_at' => now()->addDay(),
            'active_goals_count' => fake()->numberBetween(0, 5),
            'completed_goals_count' => fake()->numberBetween(0, 5),
            'current_course_id' => null,
            'weak_topics' => ['discriminant'],
            'avg_progress_percent' => fake()->numberBetween(0, 100),
            'last_summary' => fake()->paragraph(),
        ];
    }
}
