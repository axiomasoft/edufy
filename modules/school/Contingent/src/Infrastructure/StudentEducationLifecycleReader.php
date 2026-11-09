<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Application\Ports\Identity\CanonicalAccountResolver;
use Contingent\Contracts\StudentEducationLifecycle;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;

final readonly class StudentEducationLifecycleReader implements StudentEducationLifecycle
{
    public function leaves(string $studentId): array
    {
        $ids = SchoolEnrollment::query()->whereIn('student_id', app(CanonicalAccountResolver::class)->historyIds($studentId))->pluck('id');

        return array_values(EnrollmentLeave::query()->whereIn('enrollment_id', $ids)->orderBy('starts_at')->get()
            ->map(fn (EnrollmentLeave $leave): array => ['start' => $leave->starts_at->format('Y-m-d'), 'end' => $leave->ended_at?->format('Y-m-d')])->all());
    }

    public function completedOn(string $studentId): ?string
    {
        if (SchoolEnrollment::query()->whereIn('student_id', app(CanonicalAccountResolver::class)->historyIds($studentId))->whereIn('status', ['active', 'academic_leave'])->exists()) {
            return null;
        }
        $row = SchoolEnrollment::query()->whereIn('student_id', app(CanonicalAccountResolver::class)->historyIds($studentId))->where('status', 'left')->orderByDesc('left_at')->first();

        return $row?->left_at?->format('Y-m-d');
    }
}
