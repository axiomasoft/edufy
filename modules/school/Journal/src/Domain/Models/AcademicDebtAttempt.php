<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\AcademicDebtAttemptFactory;
use Journal\Domain\Enums\DebtAttemptResult;

/**
 * @property string $id
 * @property string $debt_id
 * @property int $attempt_no
 * @property CarbonImmutable $scheduled_on
 * @property CarbonImmutable|null $held_on
 * @property bool $by_commission
 * @property string|null $commission_ref
 * @property DebtAttemptResult|null $result
 * @property string|null $mark_id
 * @property string|null $recorded_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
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
