<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\StudentExpulsionFactory;
use Contingent\Domain\Enums\EnrollmentExitBasis;
use Contingent\Domain\Enums\ExpulsionStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string $school_id
 * @property ExpulsionStatus $status
 * @property string $student_id
 * @property string $enrollment_id
 * @property EnrollmentExitBasis $basis_hint
 * @property string $initiated_by
 * @property string|null $reason
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_student_expulsions')]
final class StudentExpulsion extends Model
{
    /** @use HasFactory<StudentExpulsionFactory> */
    use BelongsToSchool, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => ExpulsionStatus::class, 'requested_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime', 'basis_hint' => EnrollmentExitBasis::class];
    }

    protected static function newFactory(): StudentExpulsionFactory
    {
        return StudentExpulsionFactory::new();
    }
}
