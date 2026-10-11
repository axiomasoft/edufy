<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Application\Authorization\AuditedContingentRead;
use Identity\Application\Authorization\SchoolContextException;
use Identity\Contracts\SchoolPermissionReader;
use Identity\Tests\Support\CarrierAuditProbe;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AuditedContingentReadTest extends TestCase
{
    use DatabaseMigrations;

    public function test_sensitive_callback_runs_after_durable_audit_and_is_refused_when_permission_or_audit_fails(): void
    {
        $school = (string) Str::uuid7();
        $actor = (string) Str::uuid7();
        $permissions = new class implements SchoolPermissionReader
        {
            public int $grants = 1;

            public function roleFor(string $actorId, string $permission): ?string
            {
                if ($this->grants <= 0) {
                    return null;
                }
                $this->grants--;

                return 'school-admin';
            }

            public function actorIdsFor(string $permission): array
            {
                return [];
            }
        };
        $action = new AuditedContingentRead(tenant: app(TenantContext::class), audit: app(AuditPort::class), permissions: $permissions);
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, $action): void {
            $result = $action->execute(actorId: $actor, permission: 'app.contingent.documents.read', objectType: 'student', objectId: $actor, read: function () use ($school): string {
                $this->assertSame(1, CarrierAuditProbe::query()->where('access_kind', 'read')->whereRaw('"carrier_audit"."school_id" = ?', [$school])->count());

                return 'fixture PII';
            });
            $this->assertSame('fixture PII', $result);
            $called = false;
            try {
                $action->execute(actorId: $actor, permission: 'app.contingent.documents.read', objectType: 'student', objectId: $actor, read: function () use (&$called): void {
                    $called = true;
                });
                $this->fail('permission denial was ignored');
            } catch (SchoolContextException $e) {
                $this->assertSame('sensitive-access-denied', $e->reason);
            }
            $this->assertFalse($called);
            $this->assertSame(1, CarrierAuditProbe::query()->whereRaw('"carrier_audit"."school_id" = ?', [$school])->count());
            try {
                $permissions = new class implements SchoolPermissionReader
                {
                    public function roleFor(string $actorId, string $permission): ?string
                    {
                        return 'school-admin';
                    }

                    public function actorIdsFor(string $permission): array
                    {
                        return [];
                    }
                };
                $retry = new AuditedContingentRead(tenant: app(TenantContext::class), audit: app(AuditPort::class), permissions: $permissions);
                $retry->execute(actorId: $actor, permission: 'app.contingent.documents.read', objectType: str_repeat('x', 1000), objectId: $actor, read: function () use (&$called): void {
                    $called = true;
                });
                $this->fail('failed audit permitted PII');
            } catch (QueryException) {
                $this->assertFalse($called);
            }
        });
    }
}
