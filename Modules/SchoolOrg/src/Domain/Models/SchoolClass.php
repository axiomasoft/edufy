<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\SchoolClassFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property int|null $grade
 * @property string $academic_year_id
 * @property string|null $room_id
 * @property bool $is_active
 */
#[Table(name: 'org_classes')]
final class SchoolClass extends Model
{
    /** @use HasFactory<SchoolClassFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function newFactory(): SchoolClassFactory
    {
        return SchoolClassFactory::new();
    }
}
