<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm\Policies;

use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Clubs\Application\Ports\School\SchoolPermissionReader;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Contracts\Container\Container;

final readonly class ClubVettingPolicy
{
    public function __construct(private TenantContext|\Closure|null $tenant = null, private Container|\Closure|null $container = null) {}

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function creation(?string $actorId, array $payload): bool
    {
        return $actorId !== null && $actorId !== 'system' && ($payload['user_id'] ?? null) === $actorId
            && is_string($payload['club_id'] ?? null) && Club::query()->whereKey($payload['club_id'])->exists();
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    public function applicant(?string $actorId, array $subject): bool
    {
        if ($actorId === null || $actorId === 'system') {
            return false;
        }
        if (isset($subject['club_staff_id'])) {
            return ClubStaff::query()->whereKey($subject['club_staff_id'])->where('user_id', $actorId)->exists();
        }

        return ($subject['user_id'] ?? null) === $actorId
            && is_string($subject['club_id'] ?? null)
            && Club::query()->whereKey($subject['club_id'])->exists();
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    public function reviewer(?string $actorId, array $subject): bool
    {
        RuntimeOwnerAdmission::requireFor('school.vetting.review_authority', 'school');
        $staff = ClubStaff::query()->whereKey($subject['club_staff_id'] ?? null)->first();
        if ($staff === null || $actorId === null || $staff->user_id === $actorId || $subject['school_id'] !== $staff->school_id) {
            return false;
        }
        if ($staff->school_id === null) {
            return RuntimeOwnerAdmission::resolveCollaborator($this->container, Container::class)->make(PlatformModerationReader::class)->canReviewClubVetting(userId: $actorId);
        }

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId() === $staff->school_id
            && RuntimeOwnerAdmission::resolveCollaborator($this->container, Container::class)->make(SchoolPermissionReader::class)->roleFor(actorId: $actorId, permission: 'app.contingent.vetting.review') !== null;
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    public function moderator(?string $actorId, array $subject): bool
    {
        RuntimeOwnerAdmission::requireFor('school.vetting.review_authority', 'school');
        $staff = ClubStaff::query()->whereKey($subject['club_staff_id'] ?? null)->first();

        return $staff !== null && $actorId !== null && $actorId !== 'system' && $staff->user_id !== $actorId
            && $subject['school_id'] === $staff->school_id && RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId() === $staff->school_id
            && RuntimeOwnerAdmission::resolveCollaborator($this->container, Container::class)->make(PlatformModerationReader::class)->canReviewClubVetting(userId: $actorId);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    public function system(?string $actorId, array $subject): bool
    {
        return $actorId === null || $actorId === 'system';
    }

    /** @return list<string> */
    public function reviewerIds(?string $schoolId): array
    {
        RuntimeOwnerAdmission::requireFor('school.vetting.review_authority', 'school');
        if ($schoolId === null) {
            $moderators = RuntimeOwnerAdmission::resolveCollaborator($this->container, Container::class)->make(PlatformModerationReader::class);

            return array_values(array_filter($moderators->actorIdsForClubVetting(), fn (string $id): bool => $moderators->canReviewClubVetting(userId: $id)));
        }

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId() === $schoolId ? RuntimeOwnerAdmission::resolveCollaborator($this->container, Container::class)->make(SchoolPermissionReader::class)->actorIdsFor(permission: 'app.contingent.vetting.review') : [];
    }
}
