<?php

declare(strict_types=1);

namespace Moderation\Tests\Support;

use Edufy\Kernel\Tenancy\TenantContext;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\School\SchoolPermissionReader;
use Moderation\Application\Ports\School\SchoolStaffDirectory;

/**
 * module-local doubles of the School (staff directory, permissions) and Identity (platform moderators) owners.
 * They keep the business assertions of the legacy tests (school admins, platform moderators) without
 * loading foreign ORM; the real owners are checked against their contract doubles and in their own iterations.
 */
final class ScriptedSchool implements PlatformModerationReader, SchoolPermissionReader, SchoolStaffDirectory
{
    /** @var array<string, array<string, bool>> school => user => active */
    public array $staff = [];

    /** @var array<string, list<string>> school => reviewers (app.contingent.vetting.review) */
    public array $reviewers = [];

    /** @var list<string> */
    public array $platformModerators = [];

    public function __construct(private TenantContext $tenant) {}

    public function addStaff(string $schoolId, string $userId, bool $active = true): self
    {
        $this->staff[$schoolId][$userId] = $active;

        return $this;
    }

    public function addReviewer(string $schoolId, string $userId): self
    {
        $this->addStaff($schoolId, $userId);
        $this->reviewers[$schoolId][] = $userId;

        return $this;
    }

    public function active(string $schoolId, string $userId): ?bool
    {
        return $this->staff[$schoolId][$userId] ?? null;
    }

    public function isStaff(string $userId): bool
    {
        $school = $this->tenant->key()->storedId();

        return $school !== null && array_key_exists($userId, $this->staff[$school] ?? []);
    }

    public function roleFor(string $actorId, string $permission): ?string
    {
        return in_array($actorId, $this->actorIdsFor($permission), true) ? 'school_admin' : null;
    }

    public function actorIdsFor(string $permission): array
    {
        $school = $this->tenant->key()->storedId();

        return $school === null ? [] : ($this->reviewers[$school] ?? []);
    }

    public function canReviewClubVetting(string $userId): bool
    {
        return in_array($userId, $this->platformModerators, true);
    }

    public function actorIdsForClubVetting(): array
    {
        return $this->platformModerators;
    }
}
