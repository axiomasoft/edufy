<?php

declare(strict_types=1);

use Billing\Application\Ledger\ReadSchoolCreditActivity;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Marketplace\MarketplaceServiceProvider;

trait RegistersStorefrontProvider
{
    public function createApplication(): Application
    {
        // The storefront assertions require Marketplace before the plugin registry freezes.
        RegisterProviders::merge([MarketplaceServiceProvider::class]);

        return parent::createApplication();
    }
}

uses(ServiceTestCase::class, RegistersStorefrontProvider::class, RefreshDatabase::class);

const SCHOOL_CREDIT_READ_BEARER = 'commerce-school-credit-read-secret-01';

beforeEach(function (): void {
    BillingPolicy::forPlatform();
    config()->set('commerce.wire.credentials', [['caller' => 'school', 'sha256' => hash('sha256', SCHOOL_CREDIT_READ_BEARER), 'testing' => true,
        'operations' => ['commerce.credit_accounts.resolve', 'commerce.ledger.read']]]);
    app()->forgetInstance(WireKernel::class);
    $this->school = (string) Str::uuid7();
    $this->account = app(TenantContext::class)->runFor(TenantKey::platform(), function (): CreditAccount {
        $account = CreditAccount::factory()->create(['holder_type' => 'org_schools', 'holder_id' => $this->school, 'balance' => '0.0000']);
        $ledger = app(CreditLedger::class);
        $ledger->grant($account->id, '100.0000', '2026-10');
        $ledger->consume($account->id, '25.0000', 'school-analytics-test', (string) Str::uuid7());
        $ledger->purchase($account->id, '20.0000', 'payment', (string) Str::uuid7());

        return $account;
    });
});

function schoolCreditWire(string $path, array $payload, ?string $school, string $owner = 'commerce'): TestResponse
{
    return test()->withToken(SCHOOL_CREDIT_READ_BEARER)->postJson('/internal/v1/'.$path, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school,
            'purpose' => str_replace('/', '.', str_replace('-', '_', $path))],
        'reason' => null, 'payload' => $payload,
    ]);
}

function schoolCreditPage(string $account, ?string $school, array $overrides = []): TestResponse
{
    return schoolCreditWire('ledger/read', array_replace([
        'account_id' => $account, 'from' => null, 'to' => null, 'after_seq' => 0, 'through_seq' => null, 'limit' => 100, 'reference' => null,
    ], $overrides), $school);
}

it('serves the existing account selector and immutable typed ledger entries', function (): void {
    $native = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(ReadSchoolCreditActivity::class)->entries(
        $this->school, $this->account->id, null, null, 0, null, 100,
    ));
    expect(array_column($native['entries'], 'delta'))->toBe(['100.0000', '-25.0000', '20.0000']);
    $resolved = schoolCreditWire('credit-accounts/resolve', ['subject' => ['school_id' => $this->school, 'user_id' => null]], $this->school);
    expect($resolved->status())->toBe(200, (string) $resolved->getContent())->and($resolved->json('data.result'))->toBe($this->account->id);
    $page = schoolCreditPage($this->account->id, $this->school);
    expect($page->status())->toBe(200, (string) $page->getContent())
        ->and(array_column($page->json('data.result.entries'), 'delta'))->toBe(['100.0000', '-25.0000', '20.0000'])
        ->and($page->json('data.result.through_seq'))->toBe(3)->and($page->json('data.result.next_after_seq'))->toBeNull()
        ->and(array_column($page->json('data.result.entries'), 'account_id'))->toBe(array_fill(0, 3, $this->account->id))
        ->and(array_key_exists('comment', $page->json('data.result.entries.0')))->toBeFalse();
});

it('freezes an immutable sequence frontier across bounded pages while new entries arrive', function (): void {
    $first = schoolCreditPage($this->account->id, $this->school, ['limit' => 1]);
    expect($first->status())->toBe(200)->and($first->json('data.result.through_seq'))->toBe(3)
        ->and($first->json('data.result.next_after_seq'))->toBe(1);
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(CreditLedger::class)->grant($this->account->id, '7.0000', '2026-11'));
    $second = schoolCreditPage($this->account->id, $this->school, ['limit' => 1, 'after_seq' => 1, 'through_seq' => 3]);
    $third = schoolCreditPage($this->account->id, $this->school, ['limit' => 1, 'after_seq' => 2, 'through_seq' => 3]);
    expect(array_column($second->json('data.result.entries'), 'seq'))->toBe([2])
        ->and($second->json('data.result.next_after_seq'))->toBe(2)
        ->and(array_column($third->json('data.result.entries'), 'seq'))->toBe([3])
        ->and($third->json('data.result.next_after_seq'))->toBeNull()
        ->and(schoolCreditPage($this->account->id, $this->school)->json('data.result.through_seq'))->toBe(4);
});

it('never reads a different school account and refuses a global scope', function (): void {
    $other = (string) Str::uuid7();
    $account = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CreditAccount::factory()->create(['holder_type' => 'org_schools', 'holder_id' => $other]));
    expect(schoolCreditPage($account->id, $this->school)->status())->toBe(403)
        ->and(schoolCreditPage($this->account->id, null)->status())->toBe(403)
        ->and(schoolCreditWire('credit-accounts/resolve', ['subject' => ['school_id' => $other]], $this->school)->status())->toBe(403)
        ->and(schoolCreditWire('credit-accounts/resolve', ['subject' => ['school_id' => $this->school]], $this->school, 'school')->status())->toBe(403);
});

it('distinguishes a missing account from an answered empty date window', function (): void {
    $unknown = (string) Str::uuid7();
    $response = schoolCreditWire('credit-accounts/resolve', ['subject' => ['school_id' => $unknown]], $unknown);
    expect($response->status())->toBe(200)->and($response->json('data.result'))->toBeNull();
    $empty = schoolCreditPage($this->account->id, $this->school, ['from' => now()->addDays(2)->toAtomString(), 'to' => now()->addDays(3)->toAtomString()]);
    expect($empty->status())->toBe(200)->and($empty->json('data.result.entries'))->toBe([])
        ->and($empty->json('data.result.next_after_seq'))->toBeNull();
});

it('rejects invalid references and unbounded or inconsistent windows', function (): void {
    foreach ([['limit' => 0], ['limit' => 501], ['after_seq' => -1], ['after_seq' => 5, 'through_seq' => 3],
        ['from' => '2026-10-16T00:00:00Z', 'to' => '2026-10-15T00:00:00Z']] as $payload) {
        expect(schoolCreditPage($this->account->id, $this->school, $payload)->status())->toBe(422);
    }
    expect(schoolCreditPage('invalid', $this->school)->status())->toBe(422);
});

it('enforces caller allowlists and registers every active Commerce route', function (): void {
    config()->set('commerce.wire.credentials.0.operations', ['commerce.credit_accounts.resolve']);
    app()->forgetInstance(WireKernel::class);
    expect(schoolCreditPage($this->account->id, $this->school)->status())->toBe(403);
    $manifest = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/commerce/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
    $ops = array_filter($manifest['operations'], fn (array $op): bool => $op['status'] === 'active');
    expect(count($ops) > 0)->toBeTrue();
    foreach ($ops as $op) {
        expect(app('router')->getRoutes()->match(Request::create($op['path'], $op['method']))->uri())->toBe(ltrim($op['path'], '/'));
    }
});
