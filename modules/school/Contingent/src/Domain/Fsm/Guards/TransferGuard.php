<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Guards;

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentTransfer;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;

/** @phpstan-import-type TransferSubject from \Contingent\Application\Transfer\TransferProcessHandler */
final readonly class TransferGuard
{
    public function __construct(private TenantContext $tenant) {}

    /** @param array<string, mixed> $payload */
    public function initiate(array $payload): bool
    {
        $from = $payload['from_school_id'] ?? null;
        $to = $payload['to_school_id'] ?? null;
        $student = $payload['student_id'] ?? null;
        if (! is_string($student) || ! Str::isUuid($student) || $from === $to
            || ($from !== null && (! is_string($from) || ! Str::isUuid($from)))
            || ($to !== null && (! is_string($to) || ! Str::isUuid($to)))
            || ! in_array($this->tenant->key()->storedId(), array_filter([$from, $to]), true)) {
            return false;
        }
        if (($to === null && (! is_string($payload['reason'] ?? null) || trim($payload['reason']) === ''))
            || (isset($payload['reason']) && (! is_string($payload['reason']) || mb_strlen($payload['reason']) > 200))) {
            return false;
        }
        if ($from !== null && $this->activeId(studentId: $student, schoolId: $from) === null) {
            return false;
        }

        return ! StudentTransfer::query()->where(column: 'student_id', operator: '=', value: $student)
            ->where(column: 'from_school_id', operator: '=', value: $from)
            ->where(column: 'to_school_id', operator: '=', value: $to)
            ->whereNotIn(column: 'status', values: ['completed', 'cancelled'])->exists();
    }

    /** @param TransferSubject $subject */
    public function accept(array $subject): bool
    {
        $to = $subject['to_school_id'] ?? null;

        return is_string($to) && $this->activeId(studentId: $subject['student_id'], schoolId: $to) === null;
    }

    /** @param TransferSubject $subject */
    public function donorOpen(array $subject): bool
    {
        return $this->endpointOpen(subject: $subject, endpoint: 'from');
    }

    /** @param TransferSubject $subject */
    public function complete(array $subject): bool
    {
        return (($subject['from_school_id'] ?? null) === null || $this->endpointOpen(subject: $subject, endpoint: 'from'))
            && (($subject['to_school_id'] ?? null) === null || $this->endpointOpen(subject: $subject, endpoint: 'to'));
    }

    public function activeId(string $studentId, string $schoolId): ?string
    {
        $id = $this->tenant->runFor(new TenantKey('school', $schoolId), fn (): ?string => SchoolEnrollment::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereIn(column: 'status', values: ['active', 'academic_leave'])->first()?->id);

        return is_string($id) ? $id : null;
    }

    /** @param TransferSubject $subject */
    private function endpointOpen(array $subject, string $endpoint): bool
    {
        $school = $subject[$endpoint.'_school_id'] ?? null;
        $id = $subject[$endpoint.'_enrollment_id'] ?? null;

        return is_string($school) && is_string($id)
            && $this->tenant->runFor(new TenantKey('school', $school), fn (): bool => SchoolEnrollment::query()
                ->whereKey($id)->lockForUpdate()->where(column: 'student_id', operator: '=', value: $subject['student_id'])
                ->where(column: 'school_id', operator: '=', value: $school)
                ->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists());
    }
}
