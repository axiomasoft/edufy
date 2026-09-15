<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use AzGuard\Contracts\PermissionResolverInterface;
use AzGuard\Registry\Values\PermissionSet;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Identity\Application\Authorization\AuditedContingentReadAction;
use Identity\Application\Authorization\SchoolContextException;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\MembershipPermissionReader;
use Identity\Infrastructure\Authorization\MembershipRoleSource;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Platform\Contracts\AuditPort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\AuditLog;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class AuditedContingentReadTest extends TestCase
{
    use DatabaseMigrations;

    public function test_sensitive_callback_runs_after_durable_audit_and_is_refused_when_permission_or_audit_fails(): void
    {
        $school = School::factory()->create()->id;
        $user = User::factory()->create();
        $tenant = app(TenantContext::class);
        $permissions = \Mockery::mock(PermissionResolverInterface::class);
        $permissions->shouldReceive('forUser')->andReturn(PermissionSet::fromKeys(['app.contingent.documents.read']), PermissionSet::empty(), PermissionSet::fromKeys(['app.contingent.documents.read']));
        $action = new AuditedContingentReadAction(tenant: $tenant, audit: app(AuditPort::class), permissions: new MembershipPermissionReader(tenant: $tenant, roles: app(MembershipRoleSource::class), permissions: $permissions));
        $tenant->runForSchool(schoolId: $school, operation: function () use ($school, $user, $action): void {
            SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => $user->id]);
            SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $user->id, 'position' => 'admin']);
            $result = $action->execute(actorId: $user->id, permission: 'app.contingent.documents.read', objectType: 'student', objectId: $user->id, read: function (): string {
                $this->assertSame(1, AuditLog::query()->where('access_kind', 'read')->count());

                return 'fixture PII';
            });
            $this->assertSame('fixture PII', $result);
            $called = false;
            try {
                $action->execute(actorId: $user->id, permission: 'app.contingent.documents.read', objectType: 'student', objectId: $user->id, read: function () use (&$called): void {
                    $called = true;
                });
                $this->fail('permission denial was ignored');
            } catch (SchoolContextException $e) {
                $this->assertSame('sensitive-access-denied', $e->reason);
            }
            $this->assertFalse($called);
            $this->assertSame(1, AuditLog::query()->count());
            try {
                $action->execute(actorId: $user->id, permission: 'app.contingent.documents.read', objectType: str_repeat('x', 1000), objectId: $user->id, read: function () use (&$called): void {
                    $called = true;
                });
                $this->fail('failed audit permitted PII');
            } catch (QueryException) {
                $this->assertFalse($called);
            }

        });
    }
}
