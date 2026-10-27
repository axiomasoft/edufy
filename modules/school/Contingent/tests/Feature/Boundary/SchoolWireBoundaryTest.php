<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Contingent\Domain\Models\SchoolStaff;
use Contingent\Infrastructure\Moderation\PlatformBanStaffMembershipWriter;
use Contingent\Tests\Support\SanctionEventsConsumerCases;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\School;

/**
 * Producer boundary of the school service over the real HTTP kernel: the selected endpoint for an existing use
 * case (school.platform_ban_staff_membership.* for moderation). Component result only; the consumers switch their
 * adapters in their own iterations.
 */
final class SchoolWireBoundaryTest extends ServiceTestCase
{
    use CommittedDatabase, SanctionEventsConsumerCases;

    private const SCHOOL_WIRE_BEARER = 'school-wire-test-bearer-secret-0001';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('school.wire.credentials', [
            ['caller' => 'moderation', 'sha256' => hash('sha256', self::SCHOOL_WIRE_BEARER.'-moderation'), 'testing' => true, 'operations' => [
                'school.platform_ban_staff_membership.deactivate_all_for_user', 'school.platform_ban_staff_membership.deactivate_for_school',
                'school.platform_ban_staff_membership.restore_all_for_user', 'school.platform_ban_staff_membership.restore_for_school']],
        ]);
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
    }

    /** @param array<string, mixed> $payload */
    private function schoolWire(string $path, array $payload, ?string $school, ?string $bearer = self::SCHOOL_WIRE_BEARER): TestResponse
    {
        $client = $bearer === null ? $this->flushHeaders() : $this->withToken($bearer);

        return $client->postJson('/internal/v1/'.$path, [
            'operation_id' => (string) Str::uuid7(),
            'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null,
            'actor_credential' => null,
            'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $school, 'purpose' => str_replace(['-', '/'], ['_', '.'], $path)],
            'reason' => null,
            'payload' => $payload,
            'expected_revision' => null,
        ]);
    }

    public function test_scoped_membership_deactivation_and_restoration(): void
    {
        $user = (string) Str::uuid7();
        $school = School::factory()->create();
        $other = School::factory()->create();
        $tenant = app(TenantContext::class);
        foreach ([$school, $other] as $each) {
            $tenant->runFor(new TenantKey('school', $each->id), fn () => SchoolStaff::factory()->create(['school_id' => $each->id, 'user_id' => $user]));
        }
        $active = fn (School $each): bool => $tenant->runFor(new TenantKey('school', $each->id), fn (): bool => (bool) SchoolStaff::query()->where('user_id', $user)->value('is_active'));
        $moderation = self::SCHOOL_WIRE_BEARER.'-moderation';

        $done = $this->schoolWire('platform-ban-staff-membership/deactivate-for-school', ['user_id' => $user, 'school_id' => $school->id], $school->id, $moderation);
        expect($done->status())->toBe(200, (string) $done->getContent())->and($active($school))->toBeFalse()->and($active($other))->toBeTrue();

        $cross = $this->schoolWire('platform-ban-staff-membership/restore-for-school', ['user_id' => $user, 'school_id' => $school->id], $other->id, $moderation);
        expect($cross->status())->toBe(403)->and($active($school))->toBeFalse();

        $schoolScoped = $this->schoolWire('platform-ban-staff-membership/deactivate-all-for-user', ['user_id' => $user], $school->id, $moderation);
        expect($schoolScoped->status())->toBe(403)->and($active($other))->toBeTrue();

        $restored = $this->schoolWire('platform-ban-staff-membership/restore-for-school', ['user_id' => $user, 'school_id' => $school->id], $school->id, $moderation);
        expect($restored->status())->toBe(200, (string) $restored->getContent())->and($active($school))->toBeTrue();
    }

    public function test_platform_restore_reaches_all_school_rows_only_for_the_authorized_user_and_scope(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $otherUser = (string) Str::uuid7();
        $this->schoolScope($school, fn () => SchoolStaff::factory()->create([
            'school_id' => $school, 'user_id' => $otherUser, 'is_active' => false, 'fired_at' => now()->subDay(),
        ]));
        $untouched = $this->staffState($school, $otherUser);
        $moderation = self::SCHOOL_WIRE_BEARER.'-moderation';
        $deactivated = $this->schoolWire('platform-ban-staff-membership/deactivate-all-for-user', ['user_id' => $user], null, $moderation);
        self::assertSame(200, $deactivated->status(), $deactivated->getContent());
        self::assertFalse($this->staffState($school, $user)['is_active']);
        self::assertFalse($this->staffState($other, $user)['is_active']);

        self::assertSame(403, $this->schoolWire('platform-ban-staff-membership/restore-all-for-user', ['user_id' => $user], $school, $moderation)->status());
        self::assertSame(401, $this->schoolWire('platform-ban-staff-membership/restore-all-for-user', ['user_id' => $user], null, null)->status());
        $this->assertSanctionRejected(fn () => $this->schoolScope($school,
            fn () => (new PlatformBanStaffMembershipWriter)->restoreAllForUser($user)));
        // A platform context alone does not authorize arbitrary cross-school raw SQL.
        $this->assertSanctionRejected(fn () => $this->schoolScope(null,
            fn () => DB::table('idt_school_staff')->where('user_id', $user)->update(['is_active' => true, 'fired_at' => null])));
        self::assertFalse($this->staffState($school, $user)['is_active']);

        $restored = $this->schoolWire('platform-ban-staff-membership/restore-all-for-user', ['user_id' => $user], null, $moderation);
        self::assertSame(200, $restored->status(), $restored->getContent());
        foreach ([$school, $other] as $id) {
            self::assertTrue($this->staffState($id, $user)['is_active']);
            self::assertNull($this->staffState($id, $user)['fired_at']);
        }
        self::assertSame($untouched, $this->staffState($school, $otherUser));
    }
}
