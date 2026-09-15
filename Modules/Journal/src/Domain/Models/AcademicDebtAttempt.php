<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\AcademicDebtAttemptFactory;
use Journal\Domain\Enums\DebtAttemptResult;

#[Table(name: 'jrn_academic_debt_attempts')]
final class AcademicDebtAttempt extends Model
{
    /** @use HasFactory<AcademicDebtAttemptFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['scheduled_on' => 'immutable_date', 'held_on' => 'immutable_date', 'by_commission' => 'boolean', 'result' => DebtAttemptResult::class];
    }

    protected static function newFactory(): AcademicDebtAttemptFactory
    {
        return AcademicDebtAttemptFactory::new();
    }
}
