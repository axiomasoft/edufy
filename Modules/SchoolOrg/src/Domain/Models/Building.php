<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\BuildingFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property bool $is_active
 */
#[Table(name: 'org_buildings')]
final class Building extends Model
{
    /** @use HasFactory<BuildingFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function newFactory(): BuildingFactory
    {
        return BuildingFactory::new();
    }
}
