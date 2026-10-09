<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\AcademicDebtFactory;
use Journal\Domain\Enums\AcademicDebtStatus;
use Journal\Domain\Enums\DebtResolution;

/**
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $class_subject_id
 * @property string $academic_year_id
 * @property string|null $term_id
 * @property string|null $origin_mark_id
 * @property CarbonImmutable $opened_on
 * @property CarbonImmutable $deadline_on
 * @property AcademicDebtStatus $status
 * @property DebtResolution|null $resolution
 * @property CarbonImmutable|null $resolved_on
 * @property int $attempts_used
 * @property string $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_academic_debts')]
final class AcademicDebt extends Model
{
    /** @use HasFactory<AcademicDebtFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['opened_on' => 'immutable_date', 'deadline_on' => 'immutable_date', 'resolved_on' => 'immutable_date', 'status' => AcademicDebtStatus::class, 'resolution' => DebtResolution::class];
    }

    protected static function newFactory(): AcademicDebtFactory
    {
        return AcademicDebtFactory::new();
    }
}
