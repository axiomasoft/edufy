<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use SchoolOrg\Application\ParentProgress\ResolveParentProgressScope;
use SchoolOrg\Contracts\ParentProgressVisibilityPort;
use SchoolOrg\Domain\Models\School;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('aborts PG16 parent progress scope resolution when guardianship visibility is revoked or changes revision mid-read', function (): void {
    $school = School::factory()->create(['is_active' => true]);

    app()->instance(ParentProgressVisibilityPort::class, new class implements ParentProgressVisibilityPort
    {
        private int $calls = 0;

        public function authorizeParentProgressScope(
            string $guardianId,
            string $childId,
            string $schoolId,
            string $purpose = 'school.parent_progress.read',
        ): array
        {
            $this->calls++;

            return [
                'allowed' => $this->calls === 1,
                'visibility_revision' => $this->calls,
                'class_ids' => [],
                'consent_verified' => true,
                'reason' => $this->calls === 1 ? null : 'revoked_mid_read',
            ];
        }
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        expect(fn () => app(ResolveParentProgressScope::class)->resolve(
            guardianId: (string) Str::uuid7(),
            childId: (string) Str::uuid7(),
            schoolId: $school->id,
        ))->toThrow(AuthorizationException::class, 'PARENT_PROGRESS_VISIBILITY_REVOKED_DURING_READ');
    });
});
