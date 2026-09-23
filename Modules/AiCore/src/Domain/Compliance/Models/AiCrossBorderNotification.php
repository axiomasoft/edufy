<?php

declare(strict_types=1);

namespace AiCore\Domain\Compliance\Models;

use AiCore\Domain\Compliance\Enums\RknVerdict;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Уведомление РКН о трансграничной передаче и срок его рассмотрения.
 *
 * @property string $id
 * @property string $recipient_id
 * @property string $purpose
 * @property string $legal_basis
 * @property list<string> $subject_categories
 * @property list<string> $data_categories
 * @property CarbonImmutable $submitted_at
 * @property CarbonImmutable $review_deadline
 * @property RknVerdict $verdict
 * @property CarbonImmutable|null $verdict_at
 * @property string|null $notes
 * @property string $recorded_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'ai_cross_border_notifications')]
final class AiCrossBorderNotification extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'subject_categories' => 'array',
            'data_categories' => 'array',
            'submitted_at' => 'immutable_date',
            'review_deadline' => 'immutable_date',
            'verdict' => RknVerdict::class,
            'verdict_at' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<AiCrossBorderRecipient, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(related: AiCrossBorderRecipient::class, foreignKey: 'recipient_id');
    }
}
