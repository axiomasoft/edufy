<?php

declare(strict_types=1);

namespace App\Models\Tutoring;

use App\Enums\Tutoring\ScheduleStatus;
use App\Enums\Tutoring\ScheduleType;
use App\Models\Course\Course;
use App\Models\Education\Discipline;
use Database\Factories\Tutoring\TutorScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Расписание репетиторских занятий (recurring/one_time). Авто-генерирует записи lsn_lessons;
 * next_lesson_at — ближайшее вычисленное занятие. Время хранится с таймзоной ученика.
 */
#[Table(name: 'tut_schedules')]
#[Fillable([
    'tutor_student_id', 'course_id', 'discipline_id', 'schedule_type', 'weekday', 'start_time',
    'planned_duration_min', 'timezone', 'starts_on', 'ends_on', 'next_lesson_at', 'status',
])]
final class TutorSchedule extends Model
{
    /** @use HasFactory<TutorScheduleFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'schedule_type' => ScheduleType::class,
            'weekday' => 'integer',
            'planned_duration_min' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'next_lesson_at' => 'datetime',
            'status' => ScheduleStatus::class,
        ];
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
}
