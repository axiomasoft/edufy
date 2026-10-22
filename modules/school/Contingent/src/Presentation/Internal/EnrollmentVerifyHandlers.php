<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Contingent\Contracts\JournalStudentReader;
use Contingent\Contracts\SchoolAudienceReader;
use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * school.enrollment.verify: per-student enrollment facts of the caller's school, batched (1..200). Without date, class
 * and period the current school enrollment answers (active or academic leave); otherwise the enrollment on that date or
 * across the period. A student of another school is simply not enrolled here.
 */
final readonly class EnrollmentVerifyHandlers
{
    public function __construct(private SchoolWireScope $scope, private SchoolAudienceReader $audience, private JournalStudentReader $journal) {}

    public function verify(OperationRequest $request): HandlerResult
    {
        $schoolId = $request->payload['school_id'] ?? null;
        if (! is_string($schoolId) || $request->scope['owner'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
        $this->scope->assertSchool($request, $schoolId);
        $students = $this->students($request);
        $classId = $this->optionalUuid($request, 'class_id');
        $onDate = $this->optionalDate($request->payload['on_date'] ?? null, '/payload/on_date');
        $period = $this->period($request->payload['period'] ?? null);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => ['students' => $this->facts($schoolId, $students, $classId, $onDate, $period)]]));
    }

    /**
     * @param  list<string>  $students
     * @param  array{0: string, 1: string}|null  $period
     * @return list<array{student_id: string, enrolled: bool, class_ids: list<string>}>
     */
    private function facts(string $schoolId, array $students, ?string $classId, ?string $onDate, ?array $period): array
    {
        $from = $period[0] ?? $onDate ?? date('Y-m-d');
        $to = $period[1] ?? $onDate ?? date('Y-m-d');
        $current = $period === null && $onDate === null && $classId === null;
        $enrolledAt = $period === null && ! $current ? array_flip($this->journal->enrolledAmong($students, $from, $classId)) : [];
        $facts = [];
        foreach ($students as $student) {
            $classIds = $this->journal->classIdsOverlapping($student, $from, $to);
            if ($classId !== null) {
                $classIds = array_values(array_filter($classIds, static fn (string $id): bool => $id === $classId));
            }
            $enrolled = match (true) {
                $current => $this->audience->isStudentEnrolled($student, $schoolId),
                $period !== null => $classIds !== [],
                default => isset($enrolledAt[$student]),
            };
            $facts[] = ['student_id' => $student, 'enrolled' => $enrolled, 'class_ids' => $classIds];
        }

        return $facts;
    }

    /** @return list<string> */
    private function students(OperationRequest $request): array
    {
        $students = $request->payload['student_ids'] ?? null;
        if (! is_array($students) || ! array_is_list($students) || $students === [] || count($students) > 200) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/student_ids', 'reason' => 'school.enrollment_students_1_to_200']]);
        }
        foreach ($students as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/student_ids', 'reason' => 'school.enrollment_student_uuid']]);
            }
        }

        return array_values(array_unique($students));
    }

    private function optionalUuid(OperationRequest $request, string $field): ?string
    {
        $value = $request->payload[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/'.$field, 'reason' => 'school.enrollment_'.$field.'_uuid']]);
        }

        return $value;
    }

    private function optionalDate(mixed $value, string $pointer): ?string
    {
        if ($value === null) {
            return null;
        }
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => $pointer, 'reason' => 'school.enrollment_date_invalid']]);
        }

        return $value;
    }

    /** @return array{0: string, 1: string}|null */
    private function period(mixed $period): ?array
    {
        if ($period === null) {
            return null;
        }
        $starts = is_array($period) ? $this->optionalDate($period['starts_on'] ?? null, '/payload/period/starts_on') : null;
        $ends = is_array($period) ? $this->optionalDate($period['ends_on'] ?? null, '/payload/period/ends_on') : null;
        if ($starts === null || $ends === null || $starts > $ends) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/period', 'reason' => 'school.enrollment_period_invalid']]);
        }

        return [$starts, $ends];
    }
}
