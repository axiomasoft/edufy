<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Timetable;

use Journal\Contracts\ClassSessionWriter as JournalWriter;
use Journal\Contracts\PlannedSession;
use Timetable\Contracts\ClassSessionWriter as TimetableWriter;
use Timetable\Contracts\SessionCandidate;
use Timetable\Contracts\SessionWriteResult;

final readonly class ClassSessionWriter implements TimetableWriter
{
    public function __construct(private JournalWriter $writer) {}

    public function synchronize(string $schoolId, string $date, array $candidates): SessionWriteResult
    {
        $plans = array_map(fn (SessionCandidate $row): PlannedSession => new PlannedSession(
            classSubjectId: $row->classSubjectId, classId: $row->classId, groupId: $row->groupId,
            timetableEntryId: $row->timetableEntryId, periodId: $row->periodId,
            plannedTeacherId: $row->plannedTeacherId, roomId: $row->roomId,
            status: $row->status, deliveryMode: $row->deliveryMode,
        ), $candidates);
        $result = $this->writer->synchronize(schoolId: $schoolId, date: $date, candidates: $plans);

        return new SessionWriteResult(...$result->counts());
    }
}
