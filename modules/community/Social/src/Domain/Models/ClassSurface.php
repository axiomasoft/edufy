<?php

declare(strict_types=1);

namespace Social\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Social\Database\Factories\ClassSurfaceFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $class_id
 * @property CarbonImmutable|null $archived_at
 * @property string|null $archived_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'archived_by')]
#[Table(name: 'soc_class_surfaces')]
final class ClassSurface extends Model
{
    /** @use HasFactory<ClassSurfaceFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): ClassSurfaceFactory
    {
        return ClassSurfaceFactory::new();
    }
}
