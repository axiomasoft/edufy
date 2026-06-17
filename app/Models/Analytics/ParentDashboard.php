<?php

declare(strict_types=1);

namespace App\Models\Analytics;

use App\Enums\Analytics\DashboardType;
use App\Models\Course\Course;
use App\Models\User\User;
use Database\Factories\Analytics\ParentDashboardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Read-model родительского дашборда: предрасчитанная сводка по ученику (прогресс, цели, слабые
 * темы, ближайший урок). Может пересчитываться по требованию или кешироваться.
 */
#[Table(name: 'parent_dashboards')]
#[Fillable([
    'parent_id', 'student_id', 'dashboard_type', 'last_lesson_at', 'next_lesson_at',
    'active_goals_count', 'completed_goals_count', 'current_course_id', 'weak_topics',
    'avg_progress_percent', 'last_summary',
])]
final class ParentDashboard extends Model
{
    /** @use HasFactory<ParentDashboardFactory> */
    use HasFactory;

    use HasUuids;

    public const CREATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dashboard_type' => DashboardType::class,
            'last_lesson_at' => 'datetime',
            'next_lesson_at' => 'datetime',
            'active_goals_count' => 'integer',
            'completed_goals_count' => 'integer',
            'weak_topics' => 'array',
            'avg_progress_percent' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'parent_id');
    }

    /** @return BelongsTo<User, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /** @return BelongsTo<Course, $this> */
    public function currentCourse(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'current_course_id');
    }
}
