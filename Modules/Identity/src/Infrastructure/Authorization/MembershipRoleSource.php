<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Roles\BaseRole;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\User;
use Platform\Contracts\TenantContext;

final readonly class MembershipRoleSource
{
    public function __construct(private SchoolMembershipReader $memberships, private TenantContext $tenant) {}

    /** @return list<class-string<BaseRole>> */
    public function roles(string $userId, ?string $classId = null): array
    {
        if (User::query()->whereKey($userId)->whereNotNull('merged_into_id')->exists()) {
            return [];
        }
        $school = $this->tenant->schoolId();
        if ($school === null) {
            return [];
        }
        $facts = $this->memberships->inSchool(userId: $userId, schoolId: $school);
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
        return $this->memberships->activeStaffUserIds();
    }
}
