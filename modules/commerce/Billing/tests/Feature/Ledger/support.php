<?php

declare(strict_types=1);

use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Domain\Models\School;

function seedBillingLedger(): void
{
    // C4.1: platform is another service — seed the local platform-scope policy snapshot, not the platform seeders.
    BillingPolicy::forPlatform();
}

function ledgerAccount(string $balance = '100.0000'): CreditAccount
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($balance): CreditAccount {
        $school = School::factory()->create();

        return CreditAccount::factory()->create([
            'holder_type' => $school->getMorphClass(),
            'holder_id' => $school->id,
            'balance' => $balance,
        ]);
    });
}

function ledgerGrant(CreditAccount $account, string $amount = '100.0000'): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(CreditLedger::class)->grant(accountId: $account->id, amount: $amount, periodKey: '2026-09'),
    );
}

function ledgerChainTail(string $accountId): CreditEntry
{
    return CreditEntry::query()->where('account_id', $accountId)->orderByDesc('seq')->firstOrFail();
}
