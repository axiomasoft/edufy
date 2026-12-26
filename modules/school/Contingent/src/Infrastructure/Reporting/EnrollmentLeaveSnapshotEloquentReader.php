<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Reporting;

use Contingent\Contracts\EnrollmentLeaveSnapshotReader;
use Contingent\Domain\Models\EnrollmentLeave;

final readonly class EnrollmentLeaveSnapshotEloquentReader implements EnrollmentLeaveSnapshotReader
{
    public function readForWindow(
        string $schoolId,
        array $schoolEnrollmentIds,
        string $startsOn,
        string $endsOn,
        int $rowLimit,
        callable $formatInstant,
        string $overflowExceptionClass,
        string $overflowReason,
    ): array {
        $leaves = [];
        foreach (array_chunk($schoolEnrollmentIds, 200) as $batch) {
            $base = EnrollmentLeave::query()->useWritePdo()
                ->where('school_id', $schoolId)
                ->whereIn('enrollment_id', $batch)
                ->where('starts_at', '<=', $endsOn)
                ->select(['id', 'enrollment_id', 'school_id', 'starts_at', 'planned_until', 'ended_at', 'reason', 'created_at', 'updated_at']);
            foreach ([(clone $base)->whereNull('ended_at'), (clone $base)->where('ended_at', '>=', $startsOn)] as $branch) {
                foreach ($branch->orderBy('id')->limit($rowLimit - count($leaves) + 1)->get() as $row) {
                    $attrs = $row->getAttributes();
                    foreach ($attrs as $key => $value) {
                        $attrs[$key] = $value === null ? null : (in_array($key, ['created_at', 'updated_at'], true) ? $formatInstant((string) $value) : (string) $value);
                    }
                    $leaves[$attrs['id']] = $attrs;
                }
                if (count($leaves) > $rowLimit) {
                    throw new $overflowExceptionClass($overflowReason);
                }
            }
        }
        ksort($leaves, SORT_STRING);

        return array_values($leaves);
    }
}
