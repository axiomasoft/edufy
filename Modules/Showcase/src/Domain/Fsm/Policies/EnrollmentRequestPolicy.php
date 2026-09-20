<?php

declare(strict_types=1);

namespace Showcase\Domain\Fsm\Policies;

use Identity\Contracts\ParentRelationshipReader;
use Identity\Contracts\SchoolMembershipReader;
use Showcase\Domain\Models\Site;

final readonly class EnrollmentRequestPolicy
{
    public function __construct(
        private SchoolMembershipReader $memberships,
        private ParentRelationshipReader $parents,
    ) {}

    /** @param array<string, mixed> $payload */
    public function submit(?string $actorId, array $payload): bool
    {
        if ($actorId === null) {
            return true;
        }

        $studentUserId = $payload['student_user_id'] ?? null;
        if (! is_string($studentUserId) || $studentUserId === '') {
            return true;
        }

        return $actorId === $studentUserId
            || in_array($studentUserId, $this->parents->childrenAmong(parentId: $actorId, studentIds: [$studentUserId]), true);
    }

    /** @param array<string, mixed> $payload */
    public function register(?string $actorId, array $payload): bool
    {
        return $this->isStaff(actorId: $actorId, schoolId: $this->schoolIdFromPayload($payload), positions: ['admin', 'secretary']);
    }

    /** @param array<string, mixed> $subject */
    public function staff(?string $actorId, array $subject): bool
    {
        $schoolId = $subject['school_id'] ?? null;

        return $this->isStaff(
            actorId: $actorId,
            schoolId: is_string($schoolId) ? $schoolId : '',
            positions: ['admin', 'secretary', 'director'],
        );
    }

    /** @param array<string, mixed> $subject */
    public function cancel(?string $actorId, array $subject): bool
    {
        if ($this->staff(actorId: $actorId, subject: $subject)) {
            return true;
        }

        if ($actorId === null) {
            return false;
        }

        $studentUserId = $subject['student_user_id'] ?? null;
        if (! is_string($studentUserId) || $studentUserId === '') {
            return false;
        }

        return $actorId === $studentUserId
            || in_array($studentUserId, $this->parents->childrenAmong(parentId: $actorId, studentIds: [$studentUserId]), true);
    }

    /** @param array<string, mixed> $payload */
    private function schoolIdFromPayload(array $payload): string
    {
        $siteId = $payload['site_id'] ?? null;
        if (! is_string($siteId)) {
            return '';
        }

        $schoolId = Site::query()->whereKey($siteId)->value('school_id');

        return is_string($schoolId) ? $schoolId : '';
    }

    /** @param list<string> $positions */
    private function isStaff(?string $actorId, string $schoolId, array $positions): bool
    {
        if ($actorId === null || $schoolId === '') {
            return false;
        }

        return array_intersect($this->memberships->inSchool(userId: $actorId, schoolId: $schoolId)->positions, $positions) !== [];
    }
}
