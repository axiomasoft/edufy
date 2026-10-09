<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\StudentEnrollmentFactory;
use Contingent\Domain\Enums\ClassEnrollmentLeftReason;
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
 * @property string $class_id
 * @property string $school_id
 * @property Carbon $enrolled_at
 * @property Carbon|null $left_at
 * @property ClassEnrollmentLeftReason|null $left_reason
 * @property bool $is_active
 * @property bool $conditional_promotion
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_student_enrollments')]
final class StudentEnrollment extends Model
{
    /** @use HasFactory<StudentEnrollmentFactory> */
    use BelongsToSchool, HasEnrollmentWritePath, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['enrolled_at' => 'date', 'left_at' => 'date', 'left_reason' => ClassEnrollmentLeftReason::class, 'is_active' => 'boolean', 'conditional_promotion' => 'boolean'];
    }

    protected static function newFactory(): StudentEnrollmentFactory
    {
        return StudentEnrollmentFactory::new();
    }
}
