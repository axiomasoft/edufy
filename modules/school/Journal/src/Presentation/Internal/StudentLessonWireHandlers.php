<?php

declare(strict_types=1);

namespace Journal\Presentation\Internal;

use DateTimeImmutable;
use DateTimeInterface;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Journal\Contracts\StudentLessonData;
use Journal\Contracts\StudentLessonReader;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * C1.2: school.student_lesson_reader.for_interval (consumer: academy Clubs). One batch answer per student: complete with
 * the protected lessons in the interval, or unavailable/not_applicable with a reason (no lessons). School scope only.
 */
final readonly class StudentLessonWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private StudentLessonReader $reader) {}

    public function forInterval(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);
        /** @var list<string> $ids */
        $ids = array_values(array_map('strval', (array) $request->payload['student_ids']));
        $startsAt = new DateTimeImmutable((string) $request->payload['starts_at']);
        $endsAt = new DateTimeImmutable((string) $request->payload['ends_at']);

        return $this->scope->run($request, function () use ($schoolId, $ids, $startsAt, $endsAt): HandlerResult {
            $rows = [];
            foreach ($this->reader->forInterval($schoolId, $ids, $startsAt, $endsAt) as $result) {
                $rows[] = [
                    'student_id' => $result->studentId, 'state' => $result->state->value, 'reason' => $result->reason,
                    'lessons' => array_map(fn (StudentLessonData $l): array => ['class_subject_id' => $l->classSubjectId, 'session_id' => $l->sessionId,
                        'starts_at' => $l->startsAt->format(DateTimeInterface::RFC3339), 'ends_at' => $l->endsAt->format(DateTimeInterface::RFC3339)], array_values($result->lessons)),
                ];
            }

            return new HandlerResult(['result' => $rows]);
        });
    }
}
