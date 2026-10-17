<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\CntModuleFactory;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\StateMachine\HasStateMachine;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant scope is inherited via {@see CntCourse} → {@see KbEntry}; cnt_ tables intentionally omit school_id.
 *
 * @property string $id
 * @property string $course_id
 * @property int $sequence
 * @property int $material_revision
 * @property string $title
 * @property string|null $summary
 * @property int $target_duration_minutes
 * @property ContentModuleStatus $status
 * @property AgeRating|null $age_rating
 * @property string|null $age_rating_basis
 * @property string|null $age_rated_by
 * @property CarbonImmutable|null $age_rated_at
 * @property array<string, mixed>|null $production_manifest
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read CntCourse|null $course
 */
#[PersonalData(subject: 'attribution', via: 'content_attribution')]
#[Table(name: 'cnt_modules')]
final class CntModule extends Model
{
    /** @use HasFactory<CntModuleFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => ContentModuleStatus::class,
            'age_rating' => AgeRating::class,
            'age_rated_at' => 'immutable_datetime',
            'production_manifest' => 'array',
            'material_revision' => 'integer',
        ];
    }

    /** @return BelongsTo<CntCourse, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(related: CntCourse::class, foreignKey: 'course_id');
    }

    protected static function newFactory(): CntModuleFactory
    {
        return CntModuleFactory::new();
    }
}
