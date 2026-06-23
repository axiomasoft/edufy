<?php

declare(strict_types=1);

namespace App\Models\Lesson;

use App\Enums\Lesson\LessonStatus;
use App\Enums\Lesson\LessonType;
use App\Enums\Lesson\MissedReason;
use App\Models\AI\Session;
use App\Models\Course\Course;
use App\Models\Course\CourseStep;
use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\Education\Methodology;
use App\Models\Organization\School;
use App\Models\Organization\SchoolClass;
use App\Models\Tutoring\TutorStudent;
use App\Models\User\User;
use Carbon\CarbonInterface;
use Database\Factories\Lesson\LessonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Урок — ядро v2, объединяющее школьную помощь с ДЗ и репетиторские занятия. Управляемый
 * жизненный цикл (scheduled→active→completed/missed/cancelled/interrupted). ИИ-сессия (ai_session_id)
 * подчинена уроку (FK навешивается отдельной миграцией — цикл lessons ↔ ai_sessions).
 */
#[Table(name: 'lsn_lessons')]
#[Fillable([
    'student_id', 'lesson_type', 'status', 'discipline_id', 'school_id', 'class_id',
    'tutor_student_id', 'course_id', 'course_step_id', 'material_id', 'textbook_page_from',
    'textbook_page_to', 'methodology_id', 'ai_session_id', 'scheduled_at', 'started_at',
    'ended_at', 'duration_sec', 'planned_duration_min', 'missed_reason', 'missed_comment',
])]
final class Lesson extends Model
{
    /** @use HasFactory<LessonFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lesson_type' => LessonType::class,
            'status' => LessonStatus::class,
            'textbook_page_from' => 'integer',
            'textbook_page_to' => 'integer',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_sec' => 'integer',
            'planned_duration_min' => 'integer',
            'missed_reason' => MissedReason::class,
        ];
    }

    /**
     * Просроченные плановые уроки: ещё в статусе scheduled, а плановое время прошло
     * раньше, чем `$before` (= now минус окно ожидания). База для авто-перевода в missed.
     *
     * @param  Builder<Lesson>  $query
     */
    public function scopeOverdueScheduled(Builder $query, CarbonInterface $before): void
    {
        $query
            ->where('status', LessonStatus::Scheduled)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<', $before);
    }

    /** @return BelongsTo<User, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /** @return BelongsTo<Discipline, $this> */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /** @return BelongsTo<TutorStudent, $this> */
    public function tutorStudent(): BelongsTo
    {
        return $this->belongsTo(TutorStudent::class);
    }

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** @return BelongsTo<CourseStep, $this> */
    public function courseStep(): BelongsTo
    {
        return $this->belongsTo(CourseStep::class, 'course_step_id');
    }

    /** @return BelongsTo<Material, $this> */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /** @return BelongsTo<Methodology, $this> */
    public function methodology(): BelongsTo
    {
        return $this->belongsTo(Methodology::class);
    }

    /** @return BelongsTo<Session, $this> */
    public function aiSession(): BelongsTo
    {
        return $this->belongsTo(Session::class, 'ai_session_id');
    }

    /** @return HasMany<LessonMedia, $this> */
    public function media(): HasMany
    {
        return $this->hasMany(LessonMedia::class);
    }

    /** @return HasMany<LessonScreenshot, $this> */
    public function screenshots(): HasMany
    {
        return $this->hasMany(LessonScreenshot::class);
    }
}
