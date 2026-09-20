<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\GradeScaleFactory;
use Journal\Domain\Enums\GradeScaleType;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string|null $school_id
 * @property string $name
 * @property GradeScaleType $scale_type
 * @property array<string, mixed> $config
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'jrn_grade_scales')]
final class GradeScale extends Model
{
    /** @use HasFactory<GradeScaleFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['config' => 'array', 'is_active' => 'boolean', 'scale_type' => GradeScaleType::class];
    }

    protected static function newFactory(): GradeScaleFactory
    {
        return GradeScaleFactory::new();
    }
}
