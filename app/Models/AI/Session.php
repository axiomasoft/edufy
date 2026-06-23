<?php

declare(strict_types=1);

namespace App\Models\AI;

use App\Enums\AI\SessionStatus;
use App\Models\Education\Discipline;
use App\Models\Education\Methodology;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\SessionTask;
use App\Models\Library\DigitalTextbook;
use App\Models\Organization\School;
use App\Models\Organization\SchoolClass;
use App\Models\User\User;
use Carbon\CarbonImmutable;
use Database\Factories\AI\SessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Детальный лог ИИ-взаимодействия — в v2 подчинён уроку (lesson_id). Хранит активную страницу
 * учебника, методику, метрики сессии и какие AI-провайдеры использовались.
 */
#[Table(name: 'ai_sessions')]
#[Fillable([
    'lesson_id', 'student_id', 'school_id', 'class_id', 'discipline_id', 'methodology_id',
    'current_textbook_page', 'textbook_id', 'started_at', 'ended_at', 'duration_sec',
    'attention_avg', 'tasks_total', 'tasks_completed', 'hint_requests', 'self_corrections',
    'llm_model', 'vlm_model', 'stt_provider', 'status',
])]
final class Session extends Model
{
    /** @use HasFactory<SessionFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'current_textbook_page' => 'integer',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_sec' => 'integer',
            'attention_avg' => 'float',
            'tasks_total' => 'integer',
            'tasks_completed' => 'integer',
            'hint_requests' => 'integer',
            'self_corrections' => 'integer',
            'status' => SessionStatus::class,
        ];
    }

    /**
     * Сессии конкретного ученика — повторяемый предикат истории.
     *
     * @param  Builder<Session>  $query
     * @return Builder<Session>
     */
    public function scopeForStudent(Builder $query, string $studentId): Builder
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Только активные сессии — повторяемый предикат (каскад стирания обрывает их в interrupted).
     *
     * @param  Builder<Session>  $query
     * @return Builder<Session>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', SessionStatus::Active);
    }

    /**
     * Завершённые сессии (штатно либо прерванные) — те, по которым уже есть итоговые метрики
     * и которые попадают в родительский отчёт. Активные в отчёт не идут (ещё нет итогов).
     *
     * @param  Builder<Session>  $query
     * @return Builder<Session>
     */
    public function scopeFinished(Builder $query): Builder
    {
        return $query->whereIn('status', [SessionStatus::Completed, SessionStatus::Interrupted]);
    }

    /**
     * Сессии, стартовавшие не раньше границы окна — скользящий период отчёта.
     *
     * @param  Builder<Session>  $query
     * @return Builder<Session>
     */
    public function scopeStartedSince(Builder $query, CarbonImmutable $since): Builder
    {
        return $query->where('started_at', '>=', $since);
    }

    /** @return BelongsTo<Lesson, $this> */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /** @return BelongsTo<User, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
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

    /** @return BelongsTo<Discipline, $this> */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }

    /** @return BelongsTo<Methodology, $this> */
    public function methodology(): BelongsTo
    {
        return $this->belongsTo(Methodology::class);
    }

    /** @return BelongsTo<DigitalTextbook, $this> */
    public function textbook(): BelongsTo
    {
        return $this->belongsTo(DigitalTextbook::class, 'textbook_id');
    }

    /** @return HasMany<SessionTask, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(SessionTask::class, 'ai_session_id');
    }

    /** @return HasMany<VlmResult, $this> */
    public function vlmResults(): HasMany
    {
        return $this->hasMany(VlmResult::class, 'ai_session_id');
    }

    /** @return HasMany<CrisisEvent, $this> */
    public function crisisEvents(): HasMany
    {
        return $this->hasMany(CrisisEvent::class, 'ai_session_id');
    }
}
