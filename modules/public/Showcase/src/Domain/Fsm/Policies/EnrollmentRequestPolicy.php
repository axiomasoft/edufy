<?php

declare(strict_types=1);

namespace Showcase\Domain\Fsm\Policies;

use Closure;
use Edufy\Runtime\ServiceCatalog;
use Showcase\Application\Ports\Identity\ParentRelationshipReader;
use Showcase\Application\Ports\Identity\SchoolMembershipReader;
use Showcase\Domain\Models\Site;

final readonly class EnrollmentRequestPolicy
{
    private Closure $membershipsResolver;

    private Closure $parentsResolver;

    public function __construct(?Closure $membershipsResolver = null, ?Closure $parentsResolver = null)
    {
        $this->membershipsResolver = $membershipsResolver ?? static fn () => app()->make(SchoolMembershipReader::class);
        $this->parentsResolver = $parentsResolver ?? static fn () => app()->make(ParentRelationshipReader::class);
    }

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

        if ($actorId === $studentUserId) {
            return true;
        }

        $this->requirePrivateEnrollmentAuthorization();

        return in_array($studentUserId, ($this->parentsResolver)()->childrenAmong(parentId: $actorId, studentIds: [$studentUserId]), true);
    }

    /** @param array<string, mixed> $payload */
    public function register(?string $actorId, array $payload): bool
    {
        $this->requirePrivateEnrollmentAuthorization();

        return $this->isStaff(actorId: $actorId, schoolId: $this->schoolIdFromPayload($payload), positions: ['admin', 'secretary']);
    }

    /** @param array<string, mixed> $subject */
    public function staff(?string $actorId, array $subject): bool
    {
        $this->requirePrivateEnrollmentAuthorization();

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
            || $this->isParentOf(actorId: $actorId, studentUserId: $studentUserId);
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

        $this->requirePrivateEnrollmentAuthorization();

        return array_intersect(($this->membershipsResolver)()->inSchool(userId: $actorId, schoolId: $schoolId)->positions, $positions) !== [];
    }

    private function isParentOf(string $actorId, string $studentUserId): bool
    {
        $this->requirePrivateEnrollmentAuthorization();

        return in_array($studentUserId, ($this->parentsResolver)()->childrenAmong(parentId: $actorId, studentIds: [$studentUserId]), true);
    }

    private function requirePrivateEnrollmentAuthorization(): void
    {
        ServiceCatalog::requireCapability('public.showcase.enrollment_authorization');
    }
}
