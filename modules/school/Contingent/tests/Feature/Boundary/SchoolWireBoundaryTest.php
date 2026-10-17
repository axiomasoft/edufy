<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\School;

/**
 * C1.1 producer boundary of the school service over the real HTTP kernel: the selected endpoints for existing use
 * cases (school.school_reader.get for academy, school.platform_ban_staff_membership.* for moderation). Component
 * result only; the consumers switch their adapters in their own iterations.
 */
final class SchoolWireBoundaryTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const SCHOOL_WIRE_BEARER = 'school-wire-test-bearer-secret-0001';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('school.wire.credentials', [
            ['caller' => 'academy', 'sha256' => hash('sha256', self::SCHOOL_WIRE_BEARER), 'operations' => ['school.school_reader.get'], 'testing' => true],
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

    public function test_school_reader_scope_and_current_caller_authorization(): void
    {
        $school = School::factory()->create();
        $other = School::factory()->create();

        $ok = $this->schoolWire('school-reader/get', ['school_id' => $school->id], $school->id);
        expect($ok->status())->toBe(200, (string) $ok->getContent())
            ->and($ok->json('data.result.id'))->toBe($school->id)
            ->and($ok->json('data.result.is_active'))->toBeBool();

        $leak = $this->schoolWire('school-reader/get', ['school_id' => $other->id], $school->id);
        expect($leak->status())->toBe(403)->and($leak->json('code'))->toBe('forbidden');

        $anonymous = $this->schoolWire('school-reader/get', ['school_id' => $school->id], $school->id, null);
        expect($anonymous->status())->toBe(401);

        $wrongCaller = $this->schoolWire('school-reader/get', ['school_id' => $school->id], $school->id, self::SCHOOL_WIRE_BEARER.'-moderation');
        expect($wrongCaller->status())->toBe(403);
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
}
