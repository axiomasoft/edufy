<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Models;

use Carbon\CarbonImmutable;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Marketplace\Database\Factories\MktSubmissionFactory;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * Платформенный контур маркетплейса: колонки `school_id` нет по конструкции (инв. 97).
 * Модель намеренно вне глобального tenancy-скоупа `BelongsToSchool`.
 * Морф-цель пре-скрина: `ai_tasks.subject_type = mkt_submissions`.
 *
 * @property string $id
 * @property string $listing_id
 * @property string $submitted_by
 * @property MktSubmissionStatus $status
 * @property string|null $ai_task_id
 * @property string|null $reviewed_by
 * @property string|null $review_notes
 * @property CarbonImmutable|null $resolved_at
 * @property string|null $prescreen_verdict
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'mkt_submissions')]
final class MktSubmission extends Model
{
    /** @use HasFactory<MktSubmissionFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => MktSubmissionStatus::class,
            'resolved_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MktListing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(related: MktListing::class, foreignKey: 'listing_id');
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.models.mktsubmission.submitter');
        return $this->belongsTo(related: User::class, foreignKey: 'submitted_by');
    }

    protected static function newFactory(): MktSubmissionFactory
    {
        return MktSubmissionFactory::new();
    }
}
