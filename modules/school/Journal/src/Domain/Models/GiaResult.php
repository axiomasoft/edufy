<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\GiaResultFactory;
use Journal\Domain\Enums\GiaExamForm;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $admission_id
 * @property string $discipline_id
 * @property GiaExamForm $exam_form
 * @property int $attempt
 * @property CarbonImmutable $held_on
 * @property int|null $score
 * @property int|null $mark
 * @property bool|null $passed
 * @property string|null $external_ref
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_gia_results')]
final class GiaResult extends Model
{
    /** @use HasFactory<GiaResultFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['held_on' => 'immutable_date', 'passed' => 'boolean', 'exam_form' => GiaExamForm::class];
    }

    protected static function newFactory(): GiaResultFactory
    {
        return GiaResultFactory::new();
    }
}
