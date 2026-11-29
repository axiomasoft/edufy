<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Boundary;

use Identity\Application\Ports\Authorization\AuthorizationEngine;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** identity.global_grants.evaluate|holders: deny is an answer, a failing source fails closed, holders page by id. */
final class GlobalGrantsWireTest extends TestCase
{
    use RefreshDatabase;
    use WireTestEnvelope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowCaller('government', ['identity.global_grants.evaluate', 'identity.global_grants.holders']);
    }

    public function test_evaluate_allows_denies_and_versions_the_decision(): void
    {
        [$admin, $user] = [User::factory()->create(['is_platform_admin' => true]), User::factory()->create()];

        $allowed = $this->wire('identity.global_grants.evaluate', ['actor_id' => $admin->id, 'permission' => 'platform.administer']);
        $this->assertSame(200, $allowed->status(), (string) $allowed->getContent());
        $this->assertTrue($allowed->json('data.result.allowed'));
        $this->assertSame('platform_admin', $allowed->json('data.result.basis'));
        $this->assertNotSame('', $allowed->json('data.result.decision_version'));

        $denied = $this->wire('identity.global_grants.evaluate', ['actor_id' => $user->id, 'permission' => 'platform.administer']);
        $this->assertSame(200, $denied->status());
        $this->assertFalse($denied->json('data.result.allowed'));
        $this->assertNull($denied->json('data.result.basis'));
    }

    public function test_school_creation_checks_the_requested_country_and_current_administrator(): void
    {
        $this->allowCaller('school', ['identity.global_grants.evaluate']);
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $user = User::factory()->create();
        $blocked = User::factory()->create(['is_platform_admin' => true, 'blocked_at' => now()]);
        $context = ['country_id' => (string) Str::uuid7(), 'platform_only' => true];
        $operation = 'identity.global_grants.evaluate';
        $payload = ['permission' => 'school.create', 'context' => $context];

        foreach ([$admin->id => true, $user->id => false, $blocked->id => false] as $actor => $expected) {
            $response = $this->wire($operation, ['actor_id' => $actor] + $payload);
            $this->assertSame(200, $response->status(), (string) $response->getContent());
            $this->assertSame($expected, $response->json('data.result.allowed'));
            $this->assertNull(app(AuthorizationEngine::class)->currentContext('admin'));
        }

        $schoolScope = ['type' => 'school', 'id' => (string) Str::uuid7()];
        $response = $this->wire($operation, ['actor_id' => $admin->id] + $payload, $schoolScope);
        $this->assertSame(200, $response->status());
        $this->assertFalse($response->json('data.result.allowed'));
    }

    public function test_a_failing_grant_source_is_a_wire_error_not_a_deny(): void
    {
        $response = $this->wire('identity.global_grants.evaluate', ['actor_id' => (string) Str::uuid7(), 'permission' => 'club_vetting.review']);

        $this->assertGreaterThanOrEqual(500, $response->status(), (string) $response->getContent());
        $this->assertNull($response->json('data.result.allowed'));
    }

    public function test_holders_page_by_id_and_unknown_permissions_are_invalid(): void
    {
        $ids = collect(range(1, 3))->map(fn (): string => User::factory()->create(['is_platform_admin' => true])->id)->sort()->values()->all();

        $first = $this->wire('identity.global_grants.holders', ['permission' => 'platform.administer', 'limit' => 2]);
        $this->assertSame(200, $first->status(), (string) $first->getContent());
        $this->assertSame([$ids[0], $ids[1]], $first->json('data.result.actor_ids'));
        $this->assertSame($ids[1], $first->json('data.result.next_after_id'));
        $second = $this->wire('identity.global_grants.holders', ['permission' => 'platform.administer', 'after_id' => $ids[1], 'limit' => 2]);
        $this->assertSame([$ids[2]], $second->json('data.result.actor_ids'));
        $this->assertNull($second->json('data.result.next_after_id'));

        $this->assertSame(422, $this->wire('identity.global_grants.evaluate', ['actor_id' => $ids[0], 'permission' => 'gov.schools.dashboard.view'])->status());
        $this->assertSame(422, $this->wire('identity.global_grants.holders', ['permission' => 'school.create', 'limit' => 10])->status());
        $this->assertSame(422, $this->wire('identity.global_grants.holders', ['permission' => 'platform.administer', 'limit' => 501])->status());
    }
}
