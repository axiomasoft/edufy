<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\WireKernel;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ConsentReadWireTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'identity-ai-consent-read-secret-32';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('identity.wire.credentials', [[
            'caller' => 'ai', 'sha256' => hash('sha256', $this->secret), 'testing' => true,
            'operations' => ['identity.consent_service.current', 'identity.consent_service.current_scoped',
                'identity.consent_service.is_granted', 'identity.consent_history.revocations'],
        ]]);
        $this->app->forgetInstance(WireKernel::class);
    }

    public function test_reads_latest_decision_and_revocation_episodes_without_evidence_fields(): void
    {
        $student = User::factory()->create()->id;
        $parent = User::factory()->create()->id;
        $school = (string) Str::uuid7();
        $tenant = app(TenantContext::class);
        $records = $tenant->runFor(new TenantKey('school', $school), function () use ($student, $parent, $school): array {
            $rows = [];
            foreach ([true, false, false, true, false] as $i => $granted) {
                $rows[] = Consent::factory()->create(['student_id' => $student, 'parent_id' => $parent, 'school_id' => $school,
                    'type' => 'personal_data', 'granted' => $granted, 'granted_at' => now()->subMinutes(5 - $i),
                    'ip' => '192.0.2.1', 'user_agent' => 'private-evidence']);
            }
            // Direct owner use-case before HTTP: exceptions cannot be hidden by WireKernel's 503 response.
            $current = app(ConsentService::class)->current($student, 'personal_data', ConsentScope::School, $school);
            $this->assertFalse($current->granted);
            $this->assertSame($rows[4]->id, $current->id);

            return $rows;
        });

        $payload = ['student_id' => $student, 'type' => 'personal_data', 'scope' => 'school', 'school_id' => $school];
        $response = $this->wire('consent-service/current', $payload, $school);
        $response->assertOk();
        $this->assertSame($records[4]->id, $response->json('data.result.id'));
        $this->assertFalse($response->json('data.result.granted'));
        $this->assertStringNotContainsString('private-evidence', $response->getContent());
        $this->assertArrayNotHasKey('ip', $response->json('data.result'));
        unset($payload['scope']);
        $this->assertFalse($this->wire('consent-service/is-granted', $payload, $school)->json('data.result'));
        $revocations = $this->wire('consent-history/revocations', $payload, $school);
        $revocations->assertOk();
        $this->assertSame([$records[1]->id, $records[4]->id], array_column($revocations->json('data.result'), 'id'));
    }

    public function test_separates_platform_school_and_scoped_consents_and_reports_absence(): void
    {
        $student = User::factory()->create()->id;
        $parent = User::factory()->create()->id;
        $school = (string) Str::uuid7();
        $scopeId = (string) Str::uuid7();
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($student, $parent, $scopeId): void {
            Consent::factory()->create(['student_id' => $student, 'parent_id' => $parent, 'school_id' => null,
                'type' => 'personal_data', 'granted' => true]);
            Consent::factory()->create(['student_id' => $student, 'parent_id' => $parent, 'school_id' => null,
                'type' => 'personal_data', 'scope_type' => 'club', 'scope_id' => $scopeId, 'granted' => false]);
        });
        $base = ['student_id' => $student, 'type' => 'personal_data'];
        $platform = $this->wire('consent-service/current', $base + ['scope' => 'platform', 'school_id' => null]);
        $platform->assertOk();
        $this->assertTrue($platform->json('data.result.granted'));
        $this->assertNull($this->wire('consent-service/current', $base + ['scope' => 'school', 'school_id' => $school], $school)->json('data.result'));
        $scoped = $this->wire('consent-service/current-scoped', $base + ['scope_type' => 'club', 'scope_id' => $scopeId]);
        $scoped->assertOk();
        $this->assertFalse($scoped->json('data.result.granted'));
        $missing = $this->wire('consent-service/current', ['student_id' => (string) Str::uuid7(), 'type' => 'personal_data', 'scope' => 'platform', 'school_id' => null]);
        $missing->assertOk();
        $this->assertNull($missing->json('data.result'));
    }

    public function test_rejects_scope_mismatch_and_invalid_subject(): void
    {
        $school = (string) Str::uuid7();
        $base = ['student_id' => (string) Str::uuid7(), 'type' => 'personal_data', 'scope' => 'school', 'school_id' => $school];
        $this->wire('consent-service/current', $base)->assertStatus(422);
        $this->wire('consent-service/current', $base, (string) Str::uuid7())->assertStatus(422);
        $this->wire('consent-service/current', array_replace($base, ['scope' => 'platform']), $school)->assertStatus(422);
        $this->wire('consent-service/current', array_replace($base, ['student_id' => 'invalid']), $school)->assertStatus(422);
    }

    public function test_rejects_a_caller_without_the_operation(): void
    {
        config()->set('identity.wire.credentials', [[
            'caller' => 'ai', 'sha256' => hash('sha256', $this->secret), 'testing' => true,
            'operations' => ['identity.consent_service.is_granted'],
        ]]);
        $this->app->forgetInstance(WireKernel::class);
        $this->wire('consent-service/current', ['student_id' => (string) Str::uuid7(), 'type' => 'personal_data',
            'scope' => 'platform', 'school_id' => null])->assertStatus(403);
    }

    public function test_every_active_identity_operation_has_an_application_route(): void
    {
        $document = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/identity/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
        $operations = array_filter($document['operations'], fn (array $operation): bool => $operation['status'] === 'active');
        $this->assertNotEmpty($operations);
        foreach ($operations as $operation) {
            $route = app('router')->getRoutes()->match(Request::create($operation['path'], $operation['method']));
            $this->assertSame('Identity\\Presentation\\Internal\\IdentityWireController', $route->getActionName());
        }
    }

    private function wire(string $path, array $payload, ?string $school = null): TestResponse
    {
        return $this->withToken($this->secret)->postJson('/internal/v1/'.$path, [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null, 'actor_credential' => null, 'reason' => null,
            'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $school,
                'purpose' => str_replace(['/', '-'], ['.', '_'], $path)],
            'payload' => $payload,
        ]);
    }
}
