<?php

declare(strict_types=1);

namespace Clubs\Tests\Support;

use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\School;

/**
 * Real school-owned objects behind the real school wire kernel: school.visibility.check as Files calls it, with the
 * production handler registry, the persisted owner revision and the live applicant/reviewer rights. Foreign facts
 * are canonical accounts seeded by the identity owner (tests/owner-boundaries.json).
 */
trait ClubVisibilityFixtures
{
    protected function allowVisibilityCaller(): void
    {
        config()->set('school.wire.credentials', [['caller' => 'files', 'sha256' => hash('sha256', 'club-visibility-bearer-0000000001'), 'testing' => true,
            'operations' => ['school.visibility.check']]]);
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
    }

    protected function newSchool(): string
    {
        return School::factory()->create()->id;
    }

    protected function account(): string
    {
        return OwnerDoubles::current()->account()->id;
    }

    /** @return array{club: string, staff: string, verification: string} */
    protected function verificationOf(?string $schoolId, string $applicant, string $status = 'in_review'): array
    {
        $key = $schoolId === null ? TenantKey::platform() : new TenantKey('school', $schoolId);

        return app(TenantContext::class)->runFor($key, function () use ($schoolId, $applicant, $status): array {
            $club = Club::factory()->create(['school_id' => $schoolId]);
            $staff = ClubStaff::factory()->create(['school_id' => $schoolId, 'club_id' => $club->id, 'user_id' => $applicant]);
            $verification = ClubStaffVerification::factory()->create(['school_id' => $schoolId, 'club_staff_id' => $staff->id, 'status' => $status]);
            $staff->forceFill(['verification_id' => $verification->id])->save();

            return ['club' => $club->id, 'staff' => $staff->id, 'verification' => $verification->id];
        });
    }

    /** An active school administrator: holds app.contingent.vetting.review through the real school membership rows. */
    protected function makeReviewer(string $schoolId, string $account): string
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), fn (): string => SchoolStaff::factory()->create([
            'school_id' => $schoolId, 'user_id' => $account, 'position' => 'admin', 'is_active' => true,
        ])->id);
    }

    protected function persistedRevision(string $verificationId, ?string $schoolId): int
    {
        $key = $schoolId === null ? TenantKey::platform() : new TenantKey('school', $schoolId);

        return app(TenantContext::class)->runFor($key, fn (): int => (int) ClubStaffVerification::query()->whereKey($verificationId)->value('revision'));
    }

    protected function checkVisibility(string $objectType, string $objectId, string $account, ?string $schoolId, string $purpose, bool $platform = false): TestResponse
    {
        return $this->withToken('club-visibility-bearer-0000000001')->postJson('/internal/v1/visibility/check', [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
            'scope' => $platform ? ['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => $purpose]
                : ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose],
            'reason' => null, 'payload' => ['object_type' => $objectType, 'object_id' => $objectId, 'account_id' => $account], 'expected_revision' => null,
        ]);
    }
}
