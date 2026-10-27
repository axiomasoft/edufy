<?php

declare(strict_types=1);

use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(ServiceTestCase::class, RefreshDatabase::class);

const BILLING_READ_BEARER = 'commerce-u1-read-credential-000000001';

beforeEach(function (): void {
    BillingPolicy::forPlatform();
    config()->set('commerce.wire.credentials', [['caller' => 'ai', 'sha256' => hash('sha256', BILLING_READ_BEARER), 'testing' => true,
        'operations' => ['commerce.credit_accounts.resolve', 'commerce.ledger.read',
            'commerce.credit_account_resolver.resolve', 'commerce.credit_ledger_query.entries_for']]]);
    app()->forgetInstance(WireKernel::class);
    $this->school = (string) Str::uuid7();
    $this->reference = ['type' => 'ai_tasks', 'id' => (string) Str::uuid7()];
    $this->account = app(TenantContext::class)->runFor(TenantKey::platform(), function (): CreditAccount {
        $account = CreditAccount::factory()->create(['holder_type' => 'org_schools', 'holder_id' => $this->school, 'balance' => '0.0000']);
        $ledger = app(CreditLedger::class);
        $ledger->grant($account->id, '10.0000', '2026-10');
        $this->consume = $ledger->consume($account->id, '0.0001', $this->reference['type'], $this->reference['id']);
        $ledger->purchase($account->id, '0.0002', 'payment', (string) Str::uuid7());

        return $account;
    });
});

function billingU1Read(string $path, array $payload, ?string $school, string $owner = 'commerce'): TestResponse
{
    return test()->withToken(BILLING_READ_BEARER)->postJson('/internal/v1/'.$path, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
        'actor_credential' => null, 'reason' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'ledger.read'],
        'payload' => $payload,
    ]);
}

function billingU1Page(array $overrides = [], ?string $school = null): TestResponse
{
    return billingU1Read('ledger/read', array_replace([
        'account_id' => test()->account->id, 'from' => null, 'to' => null,
        'after_seq' => 0, 'through_seq' => null, 'limit' => 100, 'reference' => null,
    ], $overrides), $school ?? test()->school);
}

it('serves the canonical account alias with identical legacy behavior and no new account writes', function (): void {
    $payload = ['subject' => ['school_id' => $this->school, 'user_id' => null]];
    $new = billingU1Read('credit-accounts/resolve', $payload, $this->school)->assertOk();
    $old = billingU1Read('credit-account-resolver/resolve', $payload, $this->school)->assertOk();
    expect($new->json('data'))->toBe($old->json('data'))->and($new->json('data.result'))->toBe($this->account->id);
    $unknown = (string) Str::uuid7();
    billingU1Read('credit-accounts/resolve', ['subject' => ['school_id' => $unknown]], $unknown)
        ->assertOk()->assertJsonPath('data.result', null);
    expect(CreditAccount::query()->count())->toBe(1);
});

it('returns exact decimal ledger data and account-bound selectors across the immutable frontier', function (): void {
    $page = billingU1Page(['limit' => 1, 'reference' => $this->reference])->assertOk();
    expect($page->json('data.result.entries.0.delta'))->toBe('10.0000')
        ->and($page->json('data.result.consume_entry_id'))->toBe($this->consume->id)
        ->and($page->json('data.result.school_holder_id'))->toBe($this->school)
        ->and($page->json('data.result.through_seq'))->toBe(3)
        ->and($page->json('data.result.next_after_seq'))->toBe(1);
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(CreditLedger::class)->grant($this->account->id, '1.0000', '2026-11'));
    $tail = billingU1Page(['after_seq' => 1, 'through_seq' => 3, 'reference' => $this->reference])->assertOk();
    expect(array_column($tail->json('data.result.entries'), 'delta'))->toBe(['-0.0001', '0.0002'])
        ->and($tail->json('data.result.next_after_seq'))->toBeNull()
        ->and($tail->json('data.result.consume_entry_id'))->toBe($this->consume->id);
    billingU1Page(['through_seq' => 1, 'reference' => $this->reference])->assertOk()->assertJsonPath('data.result.consume_entry_id', null);
    billingU1Page(['reference' => ['type' => 'payment', 'id' => (string) Str::uuid7()]])->assertOk()->assertJsonPath('data.result.consume_entry_id', null);
});

it('distinguishes empty date windows and absent references without changing the reference lookup', function (): void {
    $empty = billingU1Page(['from' => now()->addDays(2)->toAtomString(), 'to' => now()->addDays(3)->toAtomString(),
        'reference' => $this->reference])->assertOk();
    expect($empty->json('data.result.entries'))->toBe([])->and($empty->json('data.result.next_after_seq'))->toBeNull()
        ->and($empty->json('data.result.consume_entry_id'))->toBe($this->consume->id);
    billingU1Page()->assertOk()->assertJsonPath('data.result.consume_entry_id', null);
});

it('never resolves or reads another school account or its reference', function (): void {
    $otherSchool = (string) Str::uuid7();
    $other = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($otherSchool): CreditAccount {
        $account = CreditAccount::factory()->create(['holder_type' => 'org_schools', 'holder_id' => $otherSchool, 'balance' => '10.0000']);
        app(CreditLedger::class)->consume($account->id, '1.0000', 'private', $this->reference['id']);

        return $account;
    });
    billingU1Page(['account_id' => $other->id, 'reference' => ['type' => 'private', 'id' => $this->reference['id']]])->assertForbidden();
    billingU1Page(['reference' => ['type' => 'private', 'id' => $this->reference['id']]])->assertOk()->assertJsonPath('data.result.consume_entry_id', null);
    billingU1Read('credit-accounts/resolve', ['subject' => ['school_id' => $otherSchool]], $this->school)->assertForbidden();
    $payload = ['account_id' => $this->account->id, 'from' => null, 'to' => null, 'after_seq' => 0, 'through_seq' => null, 'limit' => 1, 'reference' => null];
    billingU1Read('ledger/read', $payload, null)->assertForbidden();
    billingU1Read('ledger/read', $payload, $this->school, 'ai')->assertForbidden();
});

it('rejects invalid dates bounds and references before returning ledger facts', function (array $overrides): void {
    billingU1Page($overrides)->assertUnprocessable();
})->with([
    [['limit' => 0]], [['limit' => 501]], [['after_seq' => -1]], [['after_seq' => 5, 'through_seq' => 3]],
    [['from' => '2026-10-27T00:00:00Z', 'to' => '2026-10-26T00:00:00Z']],
    [['reference' => ['type' => 'ai_tasks', 'id' => 'invalid']]], [['reference' => ['type' => 'ai_tasks']]],
]);

it('enforces the operation allowlist and keeps legacy routes available', function (): void {
    $legacy = billingU1Read('credit-ledger-query/entries-for', ['account_id' => $this->account->id,
        'from' => null, 'to' => null, 'after_seq' => 0, 'through_seq' => null, 'limit' => 100], $this->school)->assertOk();
    expect(billingU1Page()->assertOk()->json('data.result.entries'))->toBe($legacy->json('data.result.entries'));
    config()->set('commerce.wire.credentials.0.operations', ['commerce.credit_accounts.resolve']);
    app()->forgetInstance(WireKernel::class);
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    billingU1Page()->assertForbidden();
    test()->withHeader('Authorization', 'Bearer invalid')->postJson('/internal/v1/ledger/read', [])->assertUnauthorized();
});
