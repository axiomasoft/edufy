<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Policies;

use Contingent\Application\Ports\Identity\AccountReader;
use Contingent\Application\Ports\Identity\ParentRelationshipReader;
use Contingent\Application\Ports\Identity\SchoolMembershipReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;

/** @phpstan-import-type TransferSubject from \Contingent\Application\Transfer\TransferProcessHandler */
final readonly class TransferPolicy
{
    public function __construct(private SchoolMembershipReader $memberships, private TenantContext $tenant, private AccountReader $accounts, private ParentRelationshipReader $parentLinks) {}

    /** @param array{from_school_id?: string|null, to_school_id?: string|null, initiated_by?: string, student_id?: string} $subject */
    public function initiate(?string $actorId, array $subject): bool
    {
        $studentId = $subject['student_id'] ?? null;

        return $this->involved(actorId: $actorId, subject: $subject)
            || ($actorId !== null && Str::isUuid($actorId) && is_string($studentId)
                && $this->parentLinks->linksParentToStudent(parentId: $actorId, studentId: $studentId));
    }

    /** @param array{from_school_id?: string|null, to_school_id?: string|null, initiated_by?: string, student_id?: string} $subject */
    public function involved(?string $actorId, array $subject): bool
    {
        return $this->staff(actorId: $actorId, schoolId: $subject['from_school_id'] ?? null)
            || $this->staff(actorId: $actorId, schoolId: $subject['to_school_id'] ?? null);
    }

    /** @param array{from_school_id?: string|null, to_school_id?: string|null, initiated_by?: string, student_id?: string} $subject */
    public function submit(?string $actorId, array $subject): bool
    {
        return $actorId !== null && ($actorId === ($subject['initiated_by'] ?? null) || $this->involved(actorId: $actorId, subject: $subject));
    }

    /** @param array{from_school_id?: string|null, to_school_id?: string|null, initiated_by?: string, student_id?: string} $subject */
    public function recipient(?string $actorId, array $subject): bool
    {
        return $this->tenant->key()->storedId() === ($subject['to_school_id'] ?? null)
            && $this->staff(actorId: $actorId, schoolId: $subject['to_school_id'] ?? null);
    }

    /** @param array{from_school_id?: string|null, to_school_id?: string|null, initiated_by?: string, student_id?: string} $subject */
    public function donor(?string $actorId, array $subject): bool
    {
        return $this->staff(actorId: $actorId, schoolId: $subject['from_school_id'] ?? null);
    }

    /** @param array{from_school_id?: string|null, to_school_id?: string|null, initiated_by?: string, student_id?: string} $subject */
    public function release(?string $actorId, array $subject): bool
    {
        return $this->donor(actorId: $actorId, subject: $subject)
            || ($actorId !== null && Str::isUuid($actorId)
                && $this->accounts->isPlatformAdministrator($actorId)
                && $this->memberships->schoolIds($actorId) === []);
    }

    /** @param array{from_school_id?: string|null, to_school_id?: string|null, initiated_by?: string, student_id?: string} $subject */
    public function complete(?string $actorId, array $subject): bool
    {
        $school = ($subject['to_school_id'] ?? null) ?? ($subject['from_school_id'] ?? null);

        return $actorId !== null && Str::isUuid($actorId) && $school !== null && $this->tenant->key()->storedId() === $school
            && $this->tenant->runFor(new TenantKey('school', $school), fn (): bool => in_array('admin', $this->memberships->inSchool(userId: $actorId, schoolId: $school)->positions, true));
    }

    public function staff(?string $actorId, ?string $schoolId): bool
    {
        return $actorId !== null && Str::isUuid($actorId) && $schoolId !== null
            && $this->tenant->runFor(new TenantKey('school', $schoolId), fn (): bool => array_intersect(['admin', 'secretary'], $this->memberships->inSchool(userId: $actorId, schoolId: $schoolId)->positions) !== []);
    }
}
