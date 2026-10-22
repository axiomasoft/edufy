<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\School\SchoolIntervals;
use Edufy\Runtime\CapabilityUnavailable;
use Journal\Contracts\StudentLessonReader;
use Journal\Contracts\StudentLessonReadState;

/** Projects local Journal lesson intervals into overlap decisions; unavailable lessons refuse the whole answer. */
final readonly class LocalSchoolIntervals implements SchoolIntervals
{
    public function __construct(private StudentLessonReader $reader) {}

    public function overlaps(string $schoolId, array $intervals): array
    {
        $outcomes = [];
        foreach ($intervals as $interval) {
            $results = $this->reader->forInterval(
                schoolId: $schoolId, studentIds: [$interval['student_id']], startsAt: $interval['starts_at'], endsAt: $interval['ends_at'],
            );
            $result = $results[$interval['student_id']] ?? null;
            if ($result === null || $result->state === StudentLessonReadState::Unavailable) {
                throw new CapabilityUnavailable('school.school.intervals.check', 'school', 'school.lessons_unavailable');
            }
            $overlaps = false;
            foreach ($result->lessons as $lesson) {
                $overlaps = $overlaps || ($lesson->startsAt < $interval['ends_at'] && $lesson->endsAt > $interval['starts_at']);
            }
            $outcomes[] = $overlaps;
        }

        return $outcomes;
    }
}
