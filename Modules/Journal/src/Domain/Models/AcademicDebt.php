<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\AcademicDebtFactory;
use Journal\Domain\Enums\AcademicDebtStatus;
use Journal\Domain\Enums\DebtResolution;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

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
