<?php

declare(strict_types=1);

namespace Social\Infrastructure\Clients\School;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Social\Application\Ports\School\SchoolAudience;

/** Fresh school-owned roster and structure facts in the requested school or current school tenant. */
final readonly class HttpSchoolAudience implements SchoolAudience
{
    /** @param Closure(string, ?string): CallContext $context purpose, school id (null: the current tenant school) */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function isStudentEnrolled(string $studentId, string $schoolId): bool
    {
        $purpose = 'school_audience.is_student_enrolled';
        $facts = $this->read('school.enrollment.verify', ['student_ids' => [$studentId]], $purpose, $schoolId);
        $students = $facts['students'];
        if (count($students) !== 1 || $students[0]['student_id'] !== $studentId) {
            throw $this->unavailable($purpose, 'contract_violation');
        }

        return $students[0]['enrolled'];
    }

    public function classStudentIds(string $classId, bool $includeHistorical): array
    {
        return $this->audience('class_students', ['class_id' => $classId, 'include_historical' => $includeHistorical], null, 'class_student_ids');
    }

    public function classTeacherUserIds(string $classId): array
    {
        return $this->audience('class_teachers', ['class_id' => $classId], null, 'class_teacher_user_ids');
    }

    public function schoolStudentIds(string $schoolId): array
    {
        return $this->audience('school_students', [], $schoolId, 'school_student_ids');
    }

    public function schoolStaffUserIds(string $schoolId): array
    {
        return $this->audience('school_staff', [], $schoolId, 'school_staff_user_ids');
    }

    public function classArchiveFacts(string $classId): array
    {
        $purpose = 'school_audience.class_archive_facts';
        $facts = $this->read('school.structure.read', ['class_ids' => [$classId], 'include' => ['classes']], $purpose, null);
        $classes = $facts['classes'];
        if ($classes === []) {
            throw (new ModelNotFoundException)->setModel('school_class', [$classId]);
        }
        if (count($classes) !== 1 || $classes[0]['id'] !== $classId) {
            throw $this->unavailable($purpose, 'contract_violation');
        }
        $class = $classes[0];

        return ['school_id' => $class['school_id'], 'class_id' => $class['id'], 'year_is_current' => $class['year_is_current']];
    }

    /** @param array<string, mixed> $payload */
    private function audience(string $selector, array $payload, ?string $schoolId, string $method): array
    {
        $purpose = 'school_audience.'.$method;
        $facts = $this->read('school.audience.resolve', ['selector' => $selector, ...$payload], $purpose, $schoolId);
        if ($facts['complete'] !== true) {
            throw $this->unavailable($purpose, 'incomplete');
        }

        return $facts['actor_ids'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function read(string $operation, array $payload, string $purpose, ?string $schoolId): array
    {
        $context = ($this->context)($purpose, $schoolId);
        $scope = $context->scope;
        // Class-only callers already execute in a school tenant. Never infer a global scope or relay to another owner.
        if ($scope['type'] !== 'school' || $scope['owner'] !== 'school' || ! is_string($scope['id'])
            || ($schoolId !== null && $scope['id'] !== $schoolId)) {
            throw $this->unavailable($purpose, 'school_scope_required');
        }
        $result = $this->client->call($operation, ['school_id' => $scope['id'], ...$payload], $context);
        if ($result->error === ErrorCode::NotFound && isset($payload['class_ids'])) {
            throw (new ModelNotFoundException)->setModel('school_class', $payload['class_ids']);
        }
        if (! $result->ok() || ! is_array($result->data['result'] ?? null)) {
            throw $this->unavailable($purpose, ($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        $facts = $result->data['result'];
        foreach ($facts['classes'] ?? [] as $class) {
            if ($class['school_id'] !== $scope['id']) {
                throw $this->unavailable($purpose, 'foreign_school');
            }
        }

        return $facts;
    }

    private function unavailable(string $purpose, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('community.school.'.$purpose, 'school', 'wire:'.$reason);
    }
}
