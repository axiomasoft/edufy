<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\SchoolEnrollmentFactory;
use Contingent\Domain\Enums\EducationForm;
use Contingent\Domain\Enums\EnrollmentEntryBasis;
use Contingent\Domain\Enums\EnrollmentExitBasis;
use Contingent\Domain\Enums\SchoolEnrollmentStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string|null $entry_order_id
 * @property string|null $exit_order_id
 * @property string $id
 * @property string $student_id
 * @property string $school_id
 * @property SchoolEnrollmentStatus $status
 * @property EducationForm $education_form
 * @property EnrollmentEntryBasis $entry_basis
 * @property Carbon $enrolled_at
 * @property EnrollmentExitBasis|null $exit_basis
 * @property Carbon|null $left_at
 * @property string|null $entry_order_id
 * @property string|null $exit_order_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_school_enrollments')]
final class SchoolEnrollment extends Model
{
    /** @use HasFactory<SchoolEnrollmentFactory> */
    use BelongsToSchool, HasEnrollmentWritePath, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => SchoolEnrollmentStatus::class, 'education_form' => EducationForm::class, 'entry_basis' => EnrollmentEntryBasis::class, 'exit_basis' => EnrollmentExitBasis::class, 'enrolled_at' => 'date', 'left_at' => 'date'];
    }

    protected static function newFactory(): SchoolEnrollmentFactory
    {
        return SchoolEnrollmentFactory::new();
    }
}
