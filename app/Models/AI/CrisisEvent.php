<?php

declare(strict_types=1);

namespace App\Models\AI;

use App\Enums\AI\CrisisAction;
use App\Enums\AI\CrisisCategory;
use App\Enums\AI\CrisisTriggerSource;
use App\Enums\AI\CrisisVerdict;
use App\Models\User\User;
use Database\Factories\AI\CrisisEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Кризисное событие (F-SAFE-1): детекция суицидальных маркеров, насилия, тяжёлого стресса.
 * Хранится минимально необходимый фрагмент (data minimization). Ручное ревью ≤ 24 ч,
 * review_verdict питает eval-набор детекции.
 */
#[Table(name: 'ai_crisis_events')]
#[Fillable([
    'ai_session_id', 'student_id', 'detected_at', 'trigger_source', 'category', 'confidence',
    'transcript_fragment', 'action_taken', 'parent_notified_at', 'reviewed_by', 'reviewed_at',
    'review_verdict', 'notes',
])]
final class CrisisEvent extends Model
{
    /** @use HasFactory<CrisisEventFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'detected_at' => 'datetime',
            'trigger_source' => CrisisTriggerSource::class,
            'category' => CrisisCategory::class,
            'confidence' => 'float',
            'action_taken' => CrisisAction::class,
            'parent_notified_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'review_verdict' => CrisisVerdict::class,
        ];
    }

    /**
     * Очередь ручного ревью: события без вынесенного вердикта (reviewed_at IS NULL).
     *
     * @param  Builder<CrisisEvent>  $query
     */
    public function scopeAwaitingReview(Builder $query): void
    {
        $query->whereNull('reviewed_at');
    }

    /**
     * Уже отревьюенные события (reviewed_at заполнен).
     *
     * @param  Builder<CrisisEvent>  $query
     */
    public function scopeReviewed(Builder $query): void
    {
        $query->whereNotNull('reviewed_at');
    }

    /** @return BelongsTo<Session, $this> */
    public function aiSession(): BelongsTo
    {
        return $this->belongsTo(Session::class, 'ai_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
