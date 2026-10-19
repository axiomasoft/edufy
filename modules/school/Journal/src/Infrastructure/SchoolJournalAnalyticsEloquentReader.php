<?php

declare(strict_types=1);

namespace Journal\Infrastructure;

use DateTimeImmutable;
use Journal\Contracts\SchoolJournalAnalyticsReader;
use Journal\Contracts\SchoolJournalDailyMetrics;
use Journal\Domain\Enums\AttendanceStatus;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\Mark;

final readonly class SchoolJournalAnalyticsEloquentReader implements SchoolJournalAnalyticsReader
{
    public function dailyMetrics(string $schoolId, DateTimeImmutable $date): SchoolJournalDailyMetrics
    {
        $day = $date->format('Y-m-d');
        $attendance = Attendance::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereDate(column: 'date', operator: '=', value: $day)
            ->get(['status']);

        $attendanceRate = null;
        if ($attendance->isNotEmpty()) {
            $present = $attendance->filter(fn (Attendance $row): bool => in_array($row->status, [
                AttendanceStatus::Present,
                AttendanceStatus::Late,
                AttendanceStatus::Remote,
                AttendanceStatus::Excused,
            ], true))->count();
            $attendanceRate = number_format(num: $present / $attendance->count(), decimals: 4, thousands_separator: '');
        }

        $avgMark = Mark::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereDate(column: 'created_at', operator: '=', value: $day)
            ->whereNotNull(columns: 'numeric_value')
            ->avg(column: 'numeric_value');

        return new SchoolJournalDailyMetrics(
            attendanceRate: $attendanceRate,
            avgMark: $avgMark === null ? null : number_format(num: (float) $avgMark, decimals: 2, thousands_separator: ''),
        );
    }
}
