<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Contingent\Domain\Models\SchoolEnrollment;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * C3.1: school.participants.read (consumer: academy Clubs). Students with an active or academic-leave enrollment in the
 * school, keyset-paged by student id (100 per page; the cursor is the last id). School scope of the payload school.
 */
final readonly class ParticipantsWireHandlers
{
    private const int PAGE = 100;

    public function __construct(private SchoolWireScope $scope) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);
        $cursor = $request->payload['cursor'] ?? null;

        return $this->scope->run($request, function () use ($schoolId, $cursor): HandlerResult {
            $model = new SchoolEnrollment;
            $query = SchoolEnrollment::query()
                ->where($model->qualifyColumn('school_id'), $schoolId)
                ->whereIn($model->qualifyColumn('status'), ['active', 'academic_leave']);
            if (is_string($cursor) && $cursor !== '') {
                $query->where($model->qualifyColumn('student_id'), '>', $cursor);
            }
            /** @var list<string> $ids */
            $ids = array_values(array_map('strval', $query->distinct()->orderBy($model->qualifyColumn('student_id'))
                ->limit(self::PAGE)->pluck($model->qualifyColumn('student_id'))->all()));

            return new HandlerResult(['result' => [
                'participant_ids' => $ids,
                'next_cursor' => count($ids) === self::PAGE ? $ids[self::PAGE - 1] : null,
            ]]);
        });
    }
}
