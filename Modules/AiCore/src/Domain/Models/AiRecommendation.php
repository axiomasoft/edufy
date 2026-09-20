<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Database\Factories\AiRecommendationFactory;
use AiCore\Domain\Enums\RecommendationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $student_id
 * @property string|null $school_id
 * @property string $kind
 * @property string $title
 * @property string $body
 * @property array<string, mixed> $evidence
 * @property float|null $confidence
 * @property CarbonImmutable|null $period_from
 * @property CarbonImmutable|null $period_to
 * @property string $ai_task_id
 * @property RecommendationStatus $status
 * @property bool $is_premium
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $parent_viewed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'ai_recommendations')]
final class AiRecommendation extends Model
{
    /** @use HasFactory<AiRecommendationFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'status' => RecommendationStatus::class,
            'is_premium' => 'boolean',
            'period_from' => 'immutable_date:Y-m-d',
            'period_to' => 'immutable_date:Y-m-d',
            'published_at' => 'immutable_datetime',
            'parent_viewed_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): AiRecommendationFactory
    {
        return AiRecommendationFactory::new();
    }
}
