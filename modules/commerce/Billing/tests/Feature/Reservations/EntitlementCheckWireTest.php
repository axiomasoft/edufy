<?php

declare(strict_types=1);

use Billing\Application\Entitlements\CheckAgentEntitlement;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Entitlement;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** C4.1-U4: commerce.entitlements.check answers from commerce rows at call time; unset → not_found (consumer default). */
uses(RefreshDatabase::class);

const ENTITLEMENT_BEARER = 'commerce-entitlement-bearer-0000001';

beforeEach(function (): void {
    config()->set('commerce.wire.credentials', [['caller' => 'ai', 'sha256' => hash('sha256', ENTITLEMENT_BEARER), 'testing' => true,
        'operations' => ['commerce.entitlements.check']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    $this->school = (string) Str::uuid7();
    $this->account = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): CreditAccount => CreditAccount::factory()->create([
        'holder_type' => 'org_schools', 'holder_id' => $this->school,
    ]));
});

function entitlementWire(string $school, string $agent, ?string $scopeSchool = null): TestResponse
{
    return test()->withToken(ENTITLEMENT_BEARER)->postJson('/internal/v1/entitlements/check', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'school', 'owner' => 'commerce', 'id' => $scopeSchool ?? $school, 'purpose' => 'entitlements.check'],
        'reason' => null, 'payload' => ['school_id' => $school, 'agent_code' => $agent], 'expected_revision' => null,
    ]);
}

it('serves the current grant: enabled, then revoked is never answered stale', function (): void {
    $row = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): Entitlement => Entitlement::factory()->create([
        'account_id' => $this->account->id, 'feature_code' => 'agent:tutor', 'enabled' => true, 'value' => null,
    ]));
    $on = entitlementWire($this->school, 'tutor');
    expect($on->status())->toBe(200, (string) $on->getContent())->and($on->json('data.result'))->toBeTrue();

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $row->forceFill(['enabled' => false])->save());
    expect(entitlementWire($this->school, 'tutor')->json('data.result'))->toBeFalse()
        ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn (): ?bool => app(CheckAgentEntitlement::class)->check($this->school, 'tutor')))->toBeFalse();
});

it('answers not_found when no grant is set and refuses a foreign school scope', function (): void {
    expect(entitlementWire($this->school, 'tutor')->status())->toBe(404)
        ->and(entitlementWire((string) Str::uuid7(), 'tutor')->status())->toBe(404)
        ->and(entitlementWire($this->school, 'tutor', (string) Str::uuid7())->status())->toBe(403);
});
