<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use SchoolOrg\Contracts\ScheduleAudience;
use SchoolOrg\Contracts\ScheduleSource;

/**
 * C3.1: school.schedule_source.* over the existing ScheduleSource use case for the Clubs materializer.
 * active_school_ids is a platform sweep; every other read runs in the caller's school scope (tenant-scoped SQL).
 */
final readonly class ScheduleSourceHandlers
{
    public function __construct(private SchoolWireScope $scope, private ScheduleSource $source) {}

    public function activeSchoolIds(OperationRequest $request): HandlerResult
    {
        $this->scope->assertPlatform($request);
        $after = $request->payload['after_id'] ?? null;
        $limit = $request->payload['limit'] ?? 100;

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->source->activeSchoolIds(
            is_string($after) ? $after : null, is_int($limit) ? $limit : 100)]));
    }

    public function audiences(OperationRequest $request): HandlerResult
    {
        $this->schoolScope($request);
        $ids = array_values(array_filter((array) ($request->payload['subject_ids'] ?? []), 'is_string'));

        return $this->scope->run($request, function () use ($ids): HandlerResult {
            $rows = [];
            foreach ($this->source->audiences($ids) as $audience) {
                $rows[] = self::audience($audience);
            }

            return new HandlerResult(['result' => $rows]);
        });
    }

    public function calendar(OperationRequest $request): HandlerResult
    {
        $this->schoolScope($request);
        $date = (string) $request->payload['date'];

        return $this->scope->run($request, function () use ($date): HandlerResult {
            $rows = [];
            foreach ($this->source->calendar($date) as $day) {
                $rows[] = ['type' => $day->type, 'weekday' => $day->weekday, 'grade' => $day->grade, 'class_id' => $day->classId];
            }

            return new HandlerResult(['result' => $rows]);
        });
    }

    public function assertRooms(OperationRequest $request): HandlerResult
    {
        $this->schoolScope($request);
        $ids = array_values(array_filter((array) ($request->payload['room_ids'] ?? []), 'is_string'));

        return $this->scope->run($request, function () use ($ids): HandlerResult {
            $this->source->assertRooms($ids);

            return new HandlerResult([]);
        });
    }

    public function termStartsOn(OperationRequest $request): HandlerResult
    {
        $this->schoolScope($request);
        $a = (array) $request->payload['audience'];
        $audience = new ScheduleAudience(
            subjectId: (string) $a['subject_id'], classId: $a['class_id'] ?? null, groupId: $a['group_id'] ?? null,
            teacherId: $a['teacher_id'] ?? null, academicYearId: (string) $a['academic_year_id'],
            grade: isset($a['grade']) ? (int) $a['grade'] : null, active: (bool) $a['active'], calendarClassId: $a['calendar_class_id'] ?? null,
        );
        $date = (string) $request->payload['date'];

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->source->termStartsOn($audience, $date)]));
    }

    /** @return array<string, mixed> */
    private static function audience(ScheduleAudience $a): array
    {
        return ['subject_id' => $a->subjectId, 'class_id' => $a->classId, 'group_id' => $a->groupId, 'teacher_id' => $a->teacherId,
            'academic_year_id' => $a->academicYearId, 'grade' => $a->grade, 'active' => $a->active, 'calendar_class_id' => $a->calendarClassId];
    }

    private function schoolScope(OperationRequest $request): void
    {
        if ($request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
    }
}
