<?php

declare(strict_types=1);

namespace Platform\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Platform\Domain\Models\ErasureRequest;

final class SubjectErasureAuthorizeTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string OPERATION = 'platform.subject_erasure.authorize';

    private const string COMMUNITY = 'test-community-subject-erasure-caller-credential';

    private const string OTHER = 'test-moderation-subject-erasure-caller-credential';

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.wire.credentials' => [
            ['caller' => 'community', 'sha256' => hash('sha256', self::COMMUNITY), 'operations' => [self::OPERATION], 'testing' => true],
            ['caller' => 'moderation', 'sha256' => hash('sha256', self::OTHER), 'operations' => [self::OPERATION], 'testing' => true],
        ]]);
    }

    public function test_authorizes_each_canonical_scope_and_checks_exact_order_binding(): void
    {
        foreach (['default', 'forum', 'all_spaces'] as $scope) {
            $order = $this->order($scope);
            $this->wire($order, $scope)->assertOk()
                ->assertJsonPath('data.result.authorized', true)
                ->assertJsonPath('data.result.held', false)
                ->assertJsonPath('data.result.authorization_id', $order->id)
                ->assertJsonPath('data.result.request_id', $order->id)
                ->assertJsonPath('data.result.subject_user_id', $order->subject_user_id)
                ->assertJsonPath('data.result.scope', $scope)
                ->assertJsonPath('data.result.expires_at', $order->sla_due_at->toIso8601ZuluString())
                ->assertJsonPath('data.result.holds', []);
        }

        $this->wire($order, 'default')->assertOk()
            ->assertJsonPath('data.result.denial_reason', 'subject_erasure_scope_mismatch');
        $this->wire($order, 'all_spaces', ['subject_user_id' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('data.result.authorized', false);
        $this->wire($order, 'all_spaces', ['request_id' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('data.result.authorized', false);
    }

    public function test_refuses_expired_orders_and_returns_active_holds(): void
    {
        $hold = ['hold_id' => (string) Str::uuid7(), 'reason' => 'legal_hold', 'space_id' => 'forum',
            'expires_at' => now()->addDay()->toImmutable()->toIso8601ZuluString()];
        $expiredHold = [...$hold, 'hold_id' => (string) Str::uuid7(), 'expires_at' => now()->subDay()->toImmutable()->toIso8601ZuluString()];
        $order = $this->order('forum', holds: [$hold, $expiredHold]);
        $this->wire($order, 'forum')->assertOk()
            ->assertJsonPath('data.result.authorized', true)
            ->assertJsonPath('data.result.held', true)
            ->assertJsonPath('data.result.holds', [$hold])
            ->assertJsonPath('data.result.denial_reason', 'legal_hold_active');

        $expired = $this->order('forum', expired: true);
        $this->wire($expired, 'forum')->assertOk()
            ->assertJsonPath('data.result.authorized', false)
            ->assertJsonPath('data.result.authorization_id', null)
            ->assertJsonPath('data.result.expires_at', $expired->sla_due_at->toIso8601ZuluString())
            ->assertJsonPath('data.result.denial_reason', 'subject_erasure_expired');
    }

    public function test_wire_kernel_rejects_invalid_fields_and_other_callers(): void
    {
        $order = $this->order('default');
        $this->wire($order, 'installation')->assertStatus(422)->assertJsonPath('code', 'invalid');
        foreach (['request_id', 'subject_user_id'] as $field) {
            $this->wire($order, 'default', [$field => 'invalid'])->assertStatus(422)->assertJsonPath('code', 'invalid');
        }
        $this->wire($order, 'default', bearer: self::OTHER)->assertForbidden();
    }

    private function order(string $scope, array $holds = [], bool $expired = false): ErasureRequest
    {
        $subject = (string) Str::uuid7();

        return app(TenantContext::class)->runFor(TenantKey::platform(), static fn () => ErasureRequest::factory()->create([
            'subject_user_id' => $subject,
            'requested_by' => $subject,
            'purpose' => 'erasure',
            'scope' => ['type' => 'platform', 'id' => null, 'chatom_scope' => $scope, 'holds' => $holds],
            'required_owners' => ['community'],
            'status' => 'in_progress',
            'requested_at' => now()->subDays(2),
            'sla_due_at' => $expired ? now()->subDay() : now()->addDay(),
        ]));
    }

    private function wire(ErasureRequest $order, string $scope, array $overrides = [], string $bearer = self::COMMUNITY): TestResponse
    {
        return $this->withToken($bearer)->postJson('/internal/v1/subject-erasure/authorize', [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null, 'actor_credential' => null, 'reason' => null,
            'scope' => ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'subject_erasure.authorize'],
            'payload' => $overrides + ['request_id' => $order->id, 'subject_user_id' => $order->subject_user_id, 'scope' => $scope],
        ]);
    }
}
