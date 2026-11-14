<?php

declare(strict_types=1);

namespace Contingent\Application\Enrollment;

use Contingent\Application\Documents\RequireEnrollmentOrder;
use Contingent\Contracts\EnrollmentData;
use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Enums\ClassEnrollmentLeftReason;
use Contingent\Domain\Enums\EducationForm;
use Contingent\Domain\Enums\EnrollmentEntryBasis;
use Contingent\Domain\Enums\EnrollmentExitBasis;
use Contingent\Domain\Enums\SchoolEnrollmentStatus;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Infrastructure\Enrollment\EnrollmentWriteGuard;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\SchoolClassReader;

/** The owner write path; callers must be Actions of canonical named edges. */
final readonly class EnrollmentWriter implements EnrollmentService
{
    public function __construct(
        private ActivateEnrollment $activation,
        private EnrollmentWriteGuard $writes,
        private TenantContext $tenant,
        private SchoolClassReader $classes,
        private RequireEnrollmentOrder $orders,
    ) {}

    public function activate(string $studentId, string $schoolId, string $educationForm, string $enrolledAt, string $actorId, ?string $classId = null, ?string $entryOrderId = null): EnrollmentData
    {
        return $this->activation->activate(studentId: $studentId, schoolId: $schoolId, educationForm: $educationForm, enrolledAt: $enrolledAt, actorId: $actorId, classId: $classId, entryOrderId: $entryOrderId);
    }

    public function closeSchoolEpisode(string $enrollmentId, string $leftAt, string $exitBasis, ?string $exitOrderId = null): void
    {
        $this->writes->assertOperation(__FUNCTION__);
        EnrollmentExitBasis::from($exitBasis);
        $this->date($leftAt);
        $row = SchoolEnrollment::query()->whereKey($enrollmentId)->lockForUpdate()->firstOrFail();
        if ($row->status === SchoolEnrollmentStatus::Left || $leftAt < $row->enrolled_at->format('Y-m-d')) {
            throw new LogicException('Cannot close this school episode.');
        }
        $exitOrderId = $this->orders->id(orderId: $exitOrderId, schoolId: $row->school_id);
        SchoolEnrollment::query()->whereKey($row->id)->update(['status' => 'left', 'left_at' => $leftAt, 'exit_basis' => $exitBasis, 'exit_order_id' => $exitOrderId]);
    }

    public function openSchoolEpisode(string $studentId, string $schoolId, string $educationForm, string $enrolledAt, string $entryBasis, ?string $entryOrderId = null): string
    {
        $this->writes->assertOperation(__FUNCTION__);
        TenantKey::assertColumn($this->tenant, $schoolId);
        EducationForm::from($educationForm);
        EnrollmentEntryBasis::from($entryBasis);
        $this->date($enrolledAt);
        $this->lockPair(studentId: $studentId, schoolId: $schoolId);
        if (SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: $studentId)->where(column: 'school_id', operator: '=', value: $schoolId)->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists()) {
            throw new LogicException('School episode already open.');
        }

        $entryOrderId = $this->orders->id(orderId: $entryOrderId, schoolId: $schoolId);

        return SchoolEnrollment::query()->create(['entry_order_id' => $entryOrderId, 'student_id' => $studentId, 'school_id' => $schoolId, 'education_form' => $educationForm, 'enrolled_at' => $enrolledAt, 'entry_basis' => $entryBasis, 'status' => 'active'])->id;
    }

    public function markSchoolStatus(string $enrollmentId, string $status): void
    {
        $this->writes->assertOperation(__FUNCTION__);
        if (! in_array($status, ['active', 'academic_leave'], true)) {
            throw new LogicException('Closing requires closeSchoolEpisode.');
        }
        $row = SchoolEnrollment::query()->whereKey($enrollmentId)->lockForUpdate()->firstOrFail();
        if ($row->status === SchoolEnrollmentStatus::Left) {
            throw new LogicException('Closed school episodes are immutable.');
        }
        SchoolEnrollment::query()->whereKey($row->id)->update(['status' => $status]);
    }

    public function closeClassEnrollment(string $classEnrollmentId, string $leftAt, string $leftReason, ?string $exitOrderId = null): void
    {
        $this->writes->assertOperation(__FUNCTION__);
        $this->date($leftAt);
        ClassEnrollmentLeftReason::from($leftReason);
        $row = StudentEnrollment::query()->whereKey($classEnrollmentId)->lockForUpdate()->firstOrFail();
        if (! $row->is_active || $leftAt < $row->enrolled_at->format('Y-m-d')) {
            throw new LogicException('Cannot close this class enrollment.');
        }
        $exitOrderId = $this->orders->id(orderId: $exitOrderId, schoolId: $row->school_id);
        StudentEnrollment::query()->whereKey($row->id)->update(['exit_order_id' => $exitOrderId, 'is_active' => false, 'left_at' => $leftAt, 'left_reason' => $leftReason]);
    }

    public function openClassEnrollment(string $studentId, string $schoolId, string $classId, string $enrolledAt, bool $conditionalPromotion = false, ?string $entryOrderId = null): string
    {
        $this->writes->assertOperation(__FUNCTION__);
        TenantKey::assertColumn($this->tenant, $schoolId);
        $this->date($enrolledAt);
        $class = $this->classes->get($classId);
        if ($class === null || $class->schoolId !== $schoolId) {
            throw new LogicException('Class is outside the current school.');
        }
        $this->lockPair(studentId: $studentId, schoolId: $schoolId);
        $episode = SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: $studentId)->where(column: 'school_id', operator: '=', value: $schoolId)->whereIn(column: 'status', values: ['active', 'academic_leave'])->lockForUpdate()->firstOrFail();
        if ($episode->status !== SchoolEnrollmentStatus::Active) {
            throw new LogicException('Class enrollment requires an active school episode.');
        }
        if ($enrolledAt < $episode->enrolled_at->format('Y-m-d') || StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: $studentId)->where(column: 'school_id', operator: '=', value: $schoolId)->where(column: 'is_active', operator: '=', value: true)->exists()) {
            throw new LogicException('Class enrollment already open or predates the school episode.');
        }

        $entryOrderId = $this->orders->id(orderId: $entryOrderId, schoolId: $schoolId);

        return StudentEnrollment::query()->create([
            'entry_order_id' => $entryOrderId,
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'class_id' => $classId,
            'enrolled_at' => $enrolledAt,
            'is_active' => true,
            'conditional_promotion' => $conditionalPromotion,
        ])->id;
    }

    public function openLeaveEpisode(string $enrollmentId, string $startsAt, ?string $plannedUntil, string $actorId, ?string $reason = null): string
    {
        $this->writes->assertOperation(__FUNCTION__);
        $this->date($startsAt);
        $row = SchoolEnrollment::query()->whereKey($enrollmentId)->lockForUpdate()->firstOrFail();
        if ($row->status === SchoolEnrollmentStatus::Left || $startsAt < $row->enrolled_at->format('Y-m-d')) {
            throw new LogicException('Leave requires an open school episode.');
        }
        if ($plannedUntil !== null) {
            $this->date($plannedUntil);
            if ($plannedUntil <= $startsAt) {
                throw new LogicException('Planned leave end must follow its start.');
            }
        }

        return EnrollmentLeave::query()->create(['school_id' => $row->school_id, 'enrollment_id' => $row->id, 'starts_at' => $startsAt, 'planned_until' => $plannedUntil, 'created_by' => $actorId, 'reason' => $reason])->id;
    }

    public function extendLeaveEpisode(string $leaveId, string $plannedUntil): void
    {
        $this->writes->assertOperation(__FUNCTION__);
        $this->date($plannedUntil);
        $row = EnrollmentLeave::query()->whereKey($leaveId)->lockForUpdate()->firstOrFail();
        if ($row->ended_at !== null || $plannedUntil <= $row->starts_at->format('Y-m-d') || ($row->planned_until !== null && $plannedUntil <= $row->planned_until->format('Y-m-d'))) {
            throw new LogicException('Only an open leave can be extended.');
        }
        EnrollmentLeave::query()->whereKey($row->id)->update(['planned_until' => $plannedUntil]);
    }

    public function closeLeaveEpisode(string $leaveId, string $endedAt): void
    {
        $this->writes->assertOperation(__FUNCTION__);
        $this->date($endedAt);
        $row = EnrollmentLeave::query()->whereKey($leaveId)->lockForUpdate()->firstOrFail();
        if ($row->ended_at !== null || $endedAt <= $row->starts_at->format('Y-m-d')) {
            throw new LogicException('Cannot close this leave episode.');
        }
        EnrollmentLeave::query()->whereKey($row->id)->update(['ended_at' => $endedAt]);
    }

    public function changeEducationForm(string $enrollmentId, string $educationForm): void
    {
        $this->writes->assertOperation(__FUNCTION__);
        EducationForm::from($educationForm);
        $row = SchoolEnrollment::query()->whereKey($enrollmentId)->lockForUpdate()->firstOrFail();
        if ($row->status === SchoolEnrollmentStatus::Left || $row->education_form->value === $educationForm) {
            throw new LogicException('Education form requires a change on an open episode.');
        }
        SchoolEnrollment::query()->whereKey($row->id)->update(['education_form' => $educationForm]);
    }

    private function date(string $value): void
    {
        $date = DateTimeImmutable::createFromFormat(format: '!Y-m-d', datetime: $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new LogicException('Expected an ISO calendar date.');
        }
    }

    private function lockPair(string $studentId, string $schoolId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Enrollment pair lock requires an open transaction.');
        }
        DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['enrollment:'.$schoolId.':'.$studentId]);
    }
}
