<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** identity.consent.read|grant|revoke: principal-proven actor, legal representative rule, append-only, duplicate-safe. */
final class ConsentWireTest extends TestCase
{
    use RefreshDatabase;
    use WireTestEnvelope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowCaller('social', ['identity.consent.read', 'identity.consent.grant', 'identity.consent.revoke']);
    }

    public function test_parent_grants_reads_and_revokes_and_a_duplicate_is_answered_once(): void
    {
        [$parent, $student] = [User::factory()->create(), User::factory()->create()];
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);
        $credential = $this->credential($parent, 'social');
        $operationId = (string) Str::uuid7();

        $grant = $this->wire('identity.consent.grant', ['request' => $this->request($parent, $student)], null, $operationId, $credential);
        $this->assertSame(200, $grant->status(), (string) $grant->getContent());
        $this->assertTrue($grant->json('data.result.granted'));
        $rows = $this->consents();

        $duplicate = $this->wire('identity.consent.grant', ['request' => $this->request($parent, $student)], null, $operationId, $credential);
        $this->assertSame(200, $duplicate->status());
        $this->assertSame($grant->json('data.result.id'), $duplicate->json('data.result.id'));
        $this->assertSame($rows, $this->consents());

        $read = $this->wire('identity.consent.read', ['student_id' => $student->id, 'types' => ['personal_data']]);
        $this->assertSame(200, $read->status(), (string) $read->getContent());
        $this->assertSame($grant->json('data.result.id'), $read->json('data.result.consents.0.current.id'));

        $revoke = $this->wire('identity.consent.revoke', ['request' => $this->request($parent, $student)], null, null, $credential);
        $this->assertSame(200, $revoke->status(), (string) $revoke->getContent());
        $this->assertFalse($revoke->json('data.result.granted'));
        $this->assertGreaterThan($rows, $this->consents(), 'consents are append-only');

        $after = $this->wire('identity.consent.read', ['student_id' => $student->id, 'types' => ['personal_data'], 'revocations_since' => '2000-01-01T00:00:00Z']);
        $this->assertSame($revoke->json('data.result.id'), $after->json('data.result.revocations.0.id'));
    }

    public function test_the_actor_must_be_the_credential_principal_and_a_legal_representative(): void
    {
        [$parent, $stranger, $student] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

        $this->assertSame(401, $this->wire('identity.consent.grant', ['request' => $this->request($parent, $student)])->status());
        $this->assertSame(403, $this->wire('identity.consent.grant', ['request' => $this->request($parent, $student)], null, null, $this->credential($stranger, 'social'))->status());
        $this->assertSame(403, $this->wire('identity.consent.grant', ['request' => $this->request($stranger, $student)], null, null, $this->credential($stranger, 'social'))->status());
        $this->assertSame(401, $this->wire('identity.consent.grant', ['request' => $this->request($parent, $student)], null, null, $this->credential($parent, 'ai'))->status());
        $this->assertSame(0, $this->consents());
    }

    public function test_read_validates_types_and_tenant_scope(): void
    {
        $student = (string) Str::uuid7();
        $this->assertSame(422, $this->wire('identity.consent.read', ['student_id' => $student, 'types' => []])->status());
        $this->assertSame(422, $this->wire('identity.consent.read', ['student_id' => $student, 'types' => ['x'], 'school_id' => (string) Str::uuid7()])->status());
    }

    /** @return array<string, mixed> */
    private function consents(): int
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), static fn (): int => Consent::query()->count());
    }

    private function request(User $actor, User $student): array
    {
        return ['actor_id' => $actor->id, 'student_id' => $student->id, 'type' => 'personal_data', 'scope' => 'platform', 'school_id' => null, 'policy_version' => 'v1'];
    }

    private function credential(User $user, string $audience): string
    {
        $session = app(IdentitySessionGate::class)->open($user, bin2hex(random_bytes(20)), 60);

        return (string) app(ExchangeActorCredential::class)->execute($session, $audience)['actor_credential'];
    }
}
