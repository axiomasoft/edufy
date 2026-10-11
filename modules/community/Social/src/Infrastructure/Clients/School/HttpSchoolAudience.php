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

/**
 * C1.2: roster facts are school-owned (school.school_audience.*), asked in the school scope of the current tenant.
 * Ids only. An unanswered or malformed read fails closed with CapabilityUnavailable naming the owner; a class of
 * another school is not found, as with the former findOrFail.
 */
final readonly class HttpSchoolAudience implements SchoolAudience
{
    private const string PREFIX = 'school.school_audience.';

    /** @param Closure(string, ?string): CallContext $context purpose, school id (null: the current tenant school) */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function isStudentEnrolled(string $studentId, string $schoolId): bool
    {
        $enrolled = $this->read('is_student_enrolled', ['student_id' => $studentId, 'school_id' => $schoolId], $schoolId);
        if (! is_bool($enrolled)) {
            throw $this->unavailable('is_student_enrolled', 'contract_violation');
        }

        return $enrolled;
    }

    public function classStudentIds(string $classId, bool $includeHistorical): array
    {
        return $this->ids($this->read('class_student_ids', ['class_id' => $classId, 'include_historical' => $includeHistorical], null), 'class_student_ids');
    }

    public function classTeacherUserIds(string $classId): array
    {
        return $this->ids($this->read('class_teacher_user_ids', ['class_id' => $classId], null), 'class_teacher_user_ids');
    }

    public function schoolStudentIds(string $schoolId): array
    {
        return $this->ids($this->read('school_student_ids', ['school_id' => $schoolId], $schoolId), 'school_student_ids');
    }

    public function schoolStaffUserIds(string $schoolId): array
    {
        return $this->ids($this->read('school_staff_user_ids', ['school_id' => $schoolId], $schoolId), 'school_staff_user_ids');
    }

    public function classArchiveFacts(string $classId): array
    {
        $facts = $this->read('class_archive_facts', ['class_id' => $classId], null);
        if (! is_array($facts) || ! is_string($facts['school_id'] ?? null) || ! is_string($facts['class_id'] ?? null) || ! is_bool($facts['year_is_current'] ?? null)) {
            throw $this->unavailable('class_archive_facts', 'contract_violation');
        }

        return ['school_id' => $facts['school_id'], 'class_id' => $facts['class_id'], 'year_is_current' => $facts['year_is_current']];
    }

    /** @param array<string, mixed> $payload */
    private function read(string $operation, array $payload, ?string $schoolId): mixed
    {
        $result = $this->client->call(self::PREFIX.$operation, $payload, ($this->context)('school_audience.'.$operation, $schoolId));
        if ($result->error === ErrorCode::NotFound) {
            throw (new ModelNotFoundException)->setModel('school_class', [(string) ($payload['class_id'] ?? '')]);
        }
        if (! $result->ok() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw $this->unavailable($operation, ($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $result->data['result'];
    }

    /** @return list<string> */
    private function ids(mixed $ids, string $operation): array
    {
        if (! is_array($ids) || array_filter($ids, static fn (mixed $id): bool => ! is_string($id)) !== []) {
            throw $this->unavailable($operation, 'contract_violation');
        }

        return array_values($ids);
    }

    private function unavailable(string $operation, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('community.school.school_audience.'.$operation, 'school', 'wire:'.$reason);
    }
}
