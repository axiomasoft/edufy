<?php

declare(strict_types=1);

namespace Journal\Presentation\Internal;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Journal\Contracts\StudentLessonReader;
use Journal\Contracts\StudentLessonReadState;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * C3.1: school.intervals.check (consumer: academy Clubs, bulk materialization). For each interval: does the student
 * have a protected lesson overlapping it in the scope school. A student this school cannot answer for makes the
 * whole answer unavailable (never "no overlap"); a student outside the school has no lessons here (false).
 */
final readonly class IntervalsWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private StudentLessonReader $reader) {}

    public function check(OperationRequest $request): HandlerResult
    {
        $schoolId = $request->scope['id'] ?? null;
        $this->scope->assertSchool($request, $schoolId);
        /** @var list<array{student_id: string, starts_at: string, ends_at: string}> $intervals */
        $intervals = array_values((array) $request->payload['intervals']);

        return $this->scope->run($request, function () use ($schoolId, $intervals): HandlerResult {
            $outcomes = [];
            foreach ($intervals as $index => $interval) {
                $startsAt = new DateTimeImmutable($interval['starts_at']);
                $endsAt = new DateTimeImmutable($interval['ends_at']);
                $overlaps = false;
                foreach ($this->reader->forInterval((string) $schoolId, [$interval['student_id']], $startsAt, $endsAt) as $result) {
                    if ($result->state === StudentLessonReadState::Unavailable) {
                        throw new WireException(ErrorCode::Unavailable, [['pointer' => '/payload/intervals/'.$index, 'reason' => 'school.lessons_unavailable']]);
                    }
                    foreach ($result->lessons as $lesson) {
                        $overlaps = $overlaps || ($lesson->startsAt < $endsAt && $lesson->endsAt > $startsAt);
                    }
                }
                $outcomes[] = ['index' => $index, 'overlaps' => $overlaps];
            }

            return new HandlerResult(['result' => ['outcomes' => $outcomes]]);
        });
    }
}
