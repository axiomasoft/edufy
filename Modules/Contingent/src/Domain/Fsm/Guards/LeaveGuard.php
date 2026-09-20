<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Guards;

use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\StudentEnrollment;

final class LeaveGuard
{
    /** @param array<string, mixed> $subject */
    public function canGrant(array $subject): bool
    {
        return ! EnrollmentLeave::query()->where(column: 'enrollment_id', operator: '=', value: $subject['id'])
            ->whereNull('ended_at')->exists();
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function canReturn(array $subject, array $payload): bool
    {
        return is_string($payload['class_id'] ?? null)
            && EnrollmentLeave::query()->where(column: 'enrollment_id', operator: '=', value: $subject['id'])
                ->whereNull('ended_at')->exists()
            && ! StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: $subject['student_id'])
                ->where(column: 'school_id', operator: '=', value: $subject['school_id'])
                ->where(column: 'is_active', operator: '=', value: true)->exists();
    }
}
