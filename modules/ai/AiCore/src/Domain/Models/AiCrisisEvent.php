<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Database\Factories\AiCrisisEventFactory;
use AiCore\Domain\Enums\CrisisReviewVerdict;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $student_id
 * @property CarbonImmutable $detected_at
 * @property string $trigger_source
 * @property string $category
 * @property string|null $confidence
 * @property string|null $transcript_fragment
 * @property string $action_taken
 * @property CarbonImmutable|null $parent_notified_at
 * @property string|null $notification_school_id
 * @property string|null $notification_source_event_id
 * @property string|null $notification_receipt_event_id
 * @property string|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property CrisisReviewVerdict|null $review_verdict
 * @property string|null $notes
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $source_ref
 * @property string|null $ai_task_id
 * @property string|null $ai_session_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'ai_crisis_events')]
final class AiCrisisEvent extends Model
{
    /** @use HasFactory<AiCrisisEventFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'confidence' => 'decimal:4',
            'detected_at' => 'immutable_datetime',
            'parent_notified_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'review_verdict' => CrisisReviewVerdict::class,
        ];
    }

    protected static function newFactory(): AiCrisisEventFactory
    {
        return AiCrisisEventFactory::new();
    }
}
