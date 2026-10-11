<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use AzGuard\Roles\BaseRole;
use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Application\Ports\Identity\AccountGrants;
use SchoolOrg\Application\Ports\Identity\SchoolMembershipReader;

final readonly class MembershipRoleSource
{
    public function __construct(
        private SchoolMembershipReader|Closure|null $memberships = null,
        private TenantContext|Closure|null $tenant = null,
    ) {}

    /** @return list<class-string<BaseRole>> */
    public function roles(string $userId, ?string $classId = null): array
    {
        try {
            if (app(AccountGrants::class)->isMerged($userId)) {
                return [];
            }
        } catch (CapabilityUnavailable) {
            // Merge confirmation stays with identity. School still reads its own membership rows.
        }
        $school = $this->resolveTenant()->key()->storedId();
        if ($school === null) {
            return [];
        }
        $facts = $this->resolveMemberships()->inSchool(userId: $userId, schoolId: $school);
        $roles = [];
        if ($classId !== null) {
            return in_array($classId, $facts->homeroomClassIds, true) ? [HomeroomTeacherRole::class] : [];
        }
        if ($facts->student) {
            $roles[] = StudentRole::class;
        }
        if ($facts->parent) {
            $roles[] = ParentRole::class;
        }
        foreach ($facts->positions as $position) {
            $role = match ($position) {
                'teacher' => TeacherRole::class, 'admin' => SchoolAdminRole::class, 'director' => DirectorRole::class, 'methodist' => MethodistRole::class, 'secretary' => SecretaryRole::class, default => null
            };
            if ($role !== null) {
                $roles[] = $role;
            }
        }

        return array_values(array_unique($roles));
    }

    /** @return list<string> */
    public function activeStaffUserIds(): array
    {
        return $this->resolveMemberships()->activeStaffUserIds();
    }

    private function resolveMemberships(): SchoolMembershipReader
    {
        $dependency = $this->memberships;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(SchoolMembershipReader::class));
    }

    private function resolveTenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }
}
