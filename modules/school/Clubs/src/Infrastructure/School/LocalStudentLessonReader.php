<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\School\StudentLessonData;
use Clubs\Application\Ports\School\StudentLessonReader;
use Clubs\Application\Ports\School\StudentLessonReadResult;
use Clubs\Application\Ports\School\StudentLessonReadState;
use DateTimeImmutable;
use Journal\Contracts\StudentLessonData as OwnerLesson;
use Journal\Contracts\StudentLessonReader as OwnerReader;
use Journal\Contracts\StudentLessonReadResult as OwnerResult;

final readonly class LocalStudentLessonReader implements StudentLessonReader
{
    public function __construct(private OwnerReader $reader) {}

    public function forInterval(string $schoolId, array $studentIds, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array
    {
        $results = array_map(static fn (OwnerResult $data): StudentLessonReadResult => new StudentLessonReadResult(
            studentId: $data->studentId, schoolId: $data->schoolId, startsAt: $data->startsAt, endsAt: $data->endsAt,
            state: StudentLessonReadState::from($data->state->value),
            lessons: array_map(static fn (OwnerLesson $lesson): StudentLessonData => new StudentLessonData(
                classSubjectId: $lesson->classSubjectId, sessionId: $lesson->sessionId, startsAt: $lesson->startsAt, endsAt: $lesson->endsAt,
            ), $data->lessons), reason: $data->reason,
        ), $this->reader->forInterval(schoolId: $schoolId, studentIds: $studentIds, startsAt: $startsAt, endsAt: $endsAt));
        foreach ($studentIds as $studentId) {
            $results[$studentId] ??= new StudentLessonReadResult(
                studentId: $studentId, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt,
                state: StudentLessonReadState::Unavailable, lessons: [], reason: 'not_answered',
            );
        }

        return $results;
    }
}
