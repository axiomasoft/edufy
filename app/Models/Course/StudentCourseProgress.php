<?php

declare(strict_types=1);

namespace App\Models\Course;

use App\Enums\Course\CourseProgressStatus;
use App\Models\Tutoring\TutorStudent;
use App\Models\User\User;
use Database\Factories\Course\StudentCourseProgressFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Прогресс ученика по курсу. Уникален по (student, course); current_step_id — где сейчас ученик.
 */
#[Table(name: 'crs_progress')]
#[Fillable([
    'student_id', 'course_id', 'tutor_student_id', 'current_step_id',
    'completed_steps', 'total_steps', 'started_at', 'completed_at', 'status',
])]
final class StudentCourseProgress extends Model
{
    /** @use HasFactory<StudentCourseProgressFactory> */
    use HasFactory;

    use HasUuids;

    public const CREATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'completed_steps' => 'integer',
            'total_steps' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'status' => CourseProgressStatus::class,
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
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsTo<TutorStudent, $this>
     */
    public function tutorStudent(): BelongsTo
    {
        return $this->belongsTo(TutorStudent::class);
    }

    /**
     * @return BelongsTo<CourseStep, $this>
     */
    public function currentStep(): BelongsTo
    {
        return $this->belongsTo(CourseStep::class, 'current_step_id');
    }
}
