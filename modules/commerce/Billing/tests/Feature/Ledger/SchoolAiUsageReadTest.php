<?php

declare(strict_types=1);

use Billing\Application\Ledger\ReadSchoolCreditActivity;
use Billing\Contracts\CreditAccountAuthorityPort;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Tests\Support\BillingPolicy;
use Billing\Tests\Support\SyntheticCreditAccountAuthority;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    BillingPolicy::forPlatform();
});

it('keeps Billing school credit read custody intact and denies unverified Billium reconciliation', function (): void {
    $schoolA = (string) Str::uuid7();
    $schoolB = (string) Str::uuid7();

    $accountA = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($schoolA, $schoolB): CreditAccount {
        $accA = CreditAccount::factory()->create(['holder_type' => 'org_schools', 'holder_id' => $schoolA, 'balance' => '0.0000']);
        CreditAccount::factory()->create(['holder_type' => 'org_schools', 'holder_id' => $schoolB, 'balance' => '0.0000']);
        $ledger = app(CreditLedger::class);
        $ledger->grant($accA->id, '100.0000', '2026-10');
        $ledger->consume($accA->id, '15.0000', 'bil_reservation', (string) Str::uuid7());

        return $accA;
    });

    $decision = app(CreditAccountAuthorityPort::class)->schoolBillingStatus($schoolA, '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z');
    expect($decision)->not->toBeNull();
    expect($decision->allowed)->toBeFalse()
        ->and($decision->reason)->toBe('billium.external_billing_unreconciled')
        ->and($decision->canonicalAccountId)->toBeNull();

    // Existing school credit activity read verifies school/account ownership and rejects cross-school reads.
    $page = app(TenantContext::class)->runFor(
        TenantKey::platform(),
        fn (): array => app(ReadSchoolCreditActivity::class)->entries($schoolA, $accountA->id, null, null, 0, null, 50),
    );
    expect($page['entries'])->toHaveCount(2)
        ->and($page['through_seq'])->toBe(2);

    expect(fn () => app(TenantContext::class)->runFor(
        TenantKey::platform(),
        fn (): array => app(ReadSchoolCreditActivity::class)->entries($schoolB, $accountA->id, null, null, 0, null, 50),
    ))->toThrow(AuthorizationException::class);

    // Synthetic Billium stub reports unknown/unreconciled status until canonical account is designated.
    $stub = new SyntheticCreditAccountAuthority;
    app()->instance(CreditAccountAuthorityPort::class, $stub);

    $unreconciled = app(CreditAccountAuthorityPort::class)->schoolBillingStatus($schoolA, '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z');
    expect($unreconciled->allowed)->toBeFalse()
        ->and($unreconciled->billingStatus)->toBe('unknown');

    $stub->designateCanonicalAccount($schoolA, $accountA->id);
    $reconciled = app(CreditAccountAuthorityPort::class)->schoolBillingStatus($schoolA, '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z');
    expect($reconciled->allowed)->toBeTrue()
        ->and($reconciled->billingStatus)->toBe('reconciled')
        ->and($reconciled->canonicalAccountId)->toBe($accountA->id);
});
