<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\GradeScaleFactory;
use Journal\Domain\Enums\GradeScaleType;
use Platform\Domain\Models\BelongsToSchool;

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
