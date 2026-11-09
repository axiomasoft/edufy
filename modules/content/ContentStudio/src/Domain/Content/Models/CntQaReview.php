<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\CntQaReviewFactory;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $module_id
 * @property string|null $material_basis_id
 * @property int $decision_sequence
 * @property string $reviewed_by
 * @property QaReviewVerdict $verdict
 * @property bool $consistency_ok
 * @property string|null $notes
 * @property CarbonImmutable $reviewed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'reviewed_by')]
#[Table(name: 'cnt_qa_reviews')]
final class CntQaReview extends Model
{
    /** @use HasFactory<CntQaReviewFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'verdict' => QaReviewVerdict::class,
            'consistency_ok' => 'boolean',
            'reviewed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<CntModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(CntModule::class, 'module_id');
    }

    protected static function newFactory(): CntQaReviewFactory
    {
        return CntQaReviewFactory::new();
    }
}
