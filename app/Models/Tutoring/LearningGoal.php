<?php

declare(strict_types=1);

namespace App\Models\Tutoring;

use App\Enums\Tutoring\GoalPriority;
use App\Enums\Tutoring\GoalSource;
use App\Enums\Tutoring\GoalStatus;
use App\Enums\Tutoring\GoalTargetMetric;
use App\Models\Course\Course;
use App\Models\Education\Discipline;
use App\Models\User\User;
use Database\Factories\Tutoring\LearningGoalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Структурированная учебная цель (вместо текстового поля): метрика, целевое и текущее значение,
 * прогресс, дедлайн. Питает родительский дашборд.
 */
#[Table(name: 'tut_goals')]
#[Fillable([
    'student_id', 'tutor_student_id', 'course_id', 'discipline_id', 'created_by', 'source',
    'title', 'description', 'weak_topics', 'priority', 'target_metric', 'target_value',
    'current_value', 'progress_percent', 'status', 'due_at', 'completed_at',
])]
final class LearningGoal extends Model
{
    /** @use HasFactory<LearningGoalFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => GoalSource::class,
            'weak_topics' => 'array',
            'priority' => GoalPriority::class,
            'target_metric' => GoalTargetMetric::class,
            'target_value' => 'decimal:2',
            'current_value' => 'decimal:2',
            'progress_percent' => 'integer',
            'status' => GoalStatus::class,
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * @return BelongsTo<TutorStudent, $this>
     */
    public function tutorStudent(): BelongsTo
    {
        return $this->belongsTo(TutorStudent::class);
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsTo<Discipline, $this>
     */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
