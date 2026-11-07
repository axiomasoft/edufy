<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use SchoolOrg\Application\ParentProgress\ResolveParentProgressScope;
use SchoolOrg\Contracts\ParentProgressVisibilityPort;

it('rejects ParentLink.consent_given and staff role claims as guardian consent authority before touching visibility port', function (): void {
    $tenant = app(TenantContext::class);
    $schoolId = (string) Str::uuid7();
    $port = new class implements ParentProgressVisibilityPort
    {
        public function authorizeParentProgressScope(
            string $guardianId,
            string $childId,
            string $schoolId,
            string $purpose = 'school.parent_progress.read',
        ): array
        {
            return ['allowed' => true, 'visibility_revision' => 1, 'class_ids' => [], 'consent_verified' => true, 'reason' => null];
        }
    };

    $service = new ResolveParentProgressScope($tenant, $port);

    $tenant->runFor(new TenantKey('school', $schoolId), function () use ($service, $schoolId): void {
        expect(fn () => $service->resolve('p1', 's1', $schoolId, ['rely_on_parent_link_consent_given' => true]))
            ->toThrow(AuthorizationException::class, 'PARENT_LINK_OR_STAFF_ROLE_NOT_GUARDIAN_CONSENT_AUTHORITY');

        expect(fn () => $service->resolve('t1', 's1', $schoolId, ['claimed_role' => 'homeroom_teacher']))
            ->toThrow(AuthorizationException::class, 'PARENT_LINK_OR_STAFF_ROLE_NOT_GUARDIAN_CONSENT_AUTHORITY');
    });
});
