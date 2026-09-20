<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\AcademicTermFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $term_type
 * @property int $number
 * @property string $name
 * @property int|null $grade_from
 * @property int|null $grade_to
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 */
#[Table(name: 'org_terms')]
final class AcademicTerm extends Model
{
    /** @use HasFactory<AcademicTermFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
    }

    protected static function newFactory(): AcademicTermFactory
    {
        return AcademicTermFactory::new();
    }
}
