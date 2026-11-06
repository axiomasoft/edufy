<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\School;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Messenger\Application\Ports\School\ClassStudentReader;
use Messenger\Application\Ports\School\ClassTeachingReader;
use Messenger\Application\Ports\School\JournalStudentReader;
use Messenger\Application\Ports\School\SchoolClassData;
use Messenger\Application\Ports\School\SchoolClassReader;
use Messenger\Application\Ports\School\SchoolMembershipData;
use Messenger\Application\Ports\School\SchoolMembershipReader;

/** School facts in the authoritative gate context. Each read asks the owner once, without caching or relays. */
final readonly class HttpSchoolCoreReaders implements ClassStudentReader, ClassTeachingReader, JournalStudentReader, SchoolClassReader, SchoolMembershipReader
{
    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        $membership = $this->actor($userId, $schoolId, 'school_membership_reader.in_school');

        return new SchoolMembershipData(
            student: $membership['student'] ?? false,
            parent: $membership['parent'] ?? false,
            positions: $membership['positions'] ?? [],
            homeroomClassIds: $membership['homeroom_class_ids'] ?? [],
        );
    }

    public function teaches(string $userId, string $classId, string $schoolId): bool
    {
        $membership = $this->actor($userId, $schoolId, 'class_teaching_reader.teaches');

        return in_array($classId, $membership['teaching_class_ids'] ?? [], true);
    }

    public function enrolled(string $studentId, string $date, string $schoolId, ?string $classId = null): bool
    {
        $purpose = 'journal_student_reader.enrolled';
        $facts = $this->read('school.enrollment.verify', [
            'school_id' => $schoolId, 'student_ids' => [$studentId], 'on_date' => $date, 'class_id' => $classId,
        ], $purpose, $schoolId);
        $students = $facts['students'];
        if (count($students) !== 1 || $students[0]['student_id'] !== $studentId
            || ($classId !== null && array_diff($students[0]['class_ids'], [$classId]) !== [])) {
            throw $this->unavailable($purpose, 'contract_violation');
        }

        return $students[0]['enrolled'];
    }

    public function get(string $classId, string $schoolId): ?SchoolClassData
    {
        $purpose = 'school_class_reader.get';
        $facts = $this->read('school.structure.read', [
            'school_id' => $schoolId, 'class_ids' => [$classId], 'include' => ['classes'],
        ], $purpose, $schoolId);
        $classes = $facts['classes'];
        if ($classes === []) {
            return null;
        }
        if (count($classes) !== 1 || $classes[0]['id'] !== $classId || $classes[0]['school_id'] !== $schoolId) {
            throw $this->unavailable($purpose, 'contract_violation');
        }
        $class = $classes[0];

        return new SchoolClassData($class['id'], $class['school_id'], $class['academic_year_id'], $class['grade'], $class['is_active']);
    }

    public function studentIds(string $classId, string $schoolId): array
    {
        $purpose = 'class_student_reader.student_ids';
        $facts = $this->read('school.audience.resolve', [
            'school_id' => $schoolId, 'selector' => 'class_students', 'class_id' => $classId, 'include_historical' => false,
        ], $purpose, $schoolId);
        if ($facts['complete'] !== true || count($facts['actor_ids']) > 200) {
            throw $this->unavailable($purpose, 'incomplete_or_oversized_class');
        }

        return array_values(array_unique($facts['actor_ids']));
    }

    /** @return array<string, mixed>|null */
    private function actor(string $userId, string $schoolId, string $purpose): ?array
    {
        $facts = $this->read('school.actor_context.resolve', [
            'actor_id' => $userId, 'school_id' => $schoolId, 'permissions' => [], 'purpose' => $purpose,
        ], $purpose, $schoolId);
        if ($facts['actor_id'] !== $userId || count($facts['memberships']) > 1) {
            throw $this->unavailable($purpose, 'contract_violation');
        }
        $membership = $facts['memberships'][0] ?? null;
        if ($membership !== null && $membership['school_id'] !== $schoolId) {
            throw $this->unavailable($purpose, 'foreign_school');
        }

        return $membership;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function read(string $operation, array $payload, string $purpose, string $schoolId): array
    {
        $context = ($this->context)($purpose, $schoolId);
        if ($context->scope['type'] !== 'school' || $context->scope['owner'] !== 'school' || $context->scope['id'] !== $schoolId) {
            throw $this->unavailable($purpose, 'school_scope_required');
        }
        $reply = $this->client->call($operation, $payload, $context);
        if (! $reply->ok() || $reply->pending() || ! is_array($reply->data['result'] ?? null)) {
            throw $this->unavailable($purpose, ($reply->error->value ?? 'contract_violation').':'.$reply->outcome->value);
        }

        return $reply->data['result'];
    }

    private function unavailable(string $purpose, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('community.school.'.$purpose, 'school', 'wire:'.$reason);
    }
}
