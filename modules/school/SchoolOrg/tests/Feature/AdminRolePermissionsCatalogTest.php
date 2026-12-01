<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;
use SchoolOrg\Application\Ports\Identity\AccountGrants;
use SchoolOrg\Application\Ports\School\SchoolMembershipData;
use SchoolOrg\Application\Ports\School\SchoolMembershipReader;
use SchoolOrg\Infrastructure\Authorization\MembershipPermissionReader;
use SchoolOrg\Infrastructure\Authorization\MembershipRoleSource;
use Tests\TestCase;

final class AdminRolePermissionsCatalogTest extends TestCase
{
    public function test_school_memberships_resolve_the_exact_admin_permissions(): void
    {
        $catalog = [
            'billing.read', 'billing.manage', 'tariffs.read', 'tariffs.manage', 'ai.read', 'ai.reconcile',
            'documents.read', 'documents.manage', 'storefront.manage', 'moderation.manage', 'crm.read', 'crm.manage',
        ];
        $roles = [
            'director' => ['director', $catalog],
            'admin' => ['school-admin', $catalog],
            'methodist' => ['methodist', ['ai.read', 'documents.read', 'crm.read']],
            'secretary' => ['secretary', ['documents.read', 'documents.manage', 'crm.read', 'crm.manage']],
            'student' => ['student', []],
            'parent' => ['parent', []],
        ];
        $actor = (string) Str::uuid();
        $school = (string) Str::uuid();
        $this->mock(AccountGrants::class)->shouldReceive('isMerged')->with($actor)->andReturnFalse();
        $memberships = $this->mock(SchoolMembershipReader::class);
        $tenant = app(TenantContext::class);
        $reader = new MembershipPermissionReader($tenant, new MembershipRoleSource($memberships, $tenant));

        $membership = new SchoolMembershipData(false, false, [], []);
        $memberships->shouldReceive('inSchool')->with($actor, $school)->andReturnUsing(
            static function () use (&$membership): SchoolMembershipData {
                return $membership;
            },
        );
        foreach ($roles as $position => [$role, $granted]) {
            $student = $position === 'student';
            $parent = $position === 'parent';
            $membership = new SchoolMembershipData($student, $parent, $student || $parent ? [] : [$position], []);
            $tenant->runFor(new TenantKey('school', $school), function () use ($catalog, $granted, $role, $reader, $actor): void {
                foreach ($catalog as $permission) {
                    self::assertSame(in_array($permission, $granted, true) ? $role : null,
                        $reader->roleFor($actor, 'app.admin.'.$permission), $role.' '.$permission);
                }
            });
        }
        self::assertNull($reader->roleFor($actor, 'app.admin.billing.read'));
    }
}
