<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Government;

use Journal\Contracts\SchoolAttestationCountsReader as Contract;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;

final readonly class SchoolAttestationCountsReader implements Contract
{
    public function counts(string $schoolId, string $academicYearId, string $yearStart, string $snapshotDate): array
    {
        $admissions = GiaAdmission::query()->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYearId)->where('status', 'admitted')
            ->whereBetween('decided_on', [$yearStart, $snapshotDate])->get();
        $results = GiaResult::query()->where('school_id', $schoolId)
            ->whereIn('admission_id', $admissions->modelKeys())
            ->whereBetween('held_on', [$yearStart, $snapshotDate])
            ->orderByDesc('attempt')->get()->groupBy('admission_id');
        $passed = [];
        foreach ($admissions as $admission) {
            $attempts = $results->get($admission->id);
            if ($attempts === null || $attempts->isEmpty()) {
                continue;
            }
            $latest = $attempts->unique('discipline_id');
            if ($latest->every(fn (GiaResult $result): bool => $result->passed === true)) {
                $passed[$admission->student_id] = true;
            }
        }

        return ['gia_participants_count' => $admissions->pluck('student_id')->unique()->count(), 'gia_passed_count' => count($passed)];
    }
}
