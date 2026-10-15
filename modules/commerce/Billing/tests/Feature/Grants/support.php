<?php

declare(strict_types=1);

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Enums\EntitlementFeature;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Entitlement;
use Billing\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;

require_once __DIR__.'/../Ledger/support.php';

function grantsSchoolAccount(SchoolRef $school, string $balance = '0.0000'): CreditAccount
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($school, $balance): CreditAccount {
        return CreditAccount::factory()->create([
            'holder_type' => $school->getMorphClass(),
            'holder_id' => $school->id,
            'balance' => $balance,
        ]);
    });
}

function grantsAiCreditsEntitlement(CreditAccount $account, string $value = '1000.0000'): Entitlement
{
    return app(TenantContext::class)->runFor(TenantKey::platform(),
        fn (): Entitlement => Entitlement::factory()->create([
            'account_id' => $account->id,
            'feature_code' => EntitlementFeature::AiCredits->value,
            'enabled' => true,
            'value' => $value,
            'reset_interval' => 'month',
        ]),
    );
}

function grantsAgentEntitlement(CreditAccount $account, string $agentCode, bool $enabled): Entitlement
{
    return app(TenantContext::class)->runFor(TenantKey::platform(),
        fn (): Entitlement => Entitlement::factory()->create([
            'account_id' => $account->id,
            'feature_code' => 'agent:'.$agentCode,
            'enabled' => $enabled,
            'value' => null,
            'reset_interval' => null,
        ]),
    );
}

function grantsSetPurchasedExpiryMonths(int $months): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(SettingsPort::class)->put(
            key: 'billing.purchased_expiry_months',
            level: 'platform',
            scopeId: null,
            value: $months,
        ),
    );
}

function grantsSeedCanonVariantB(CreditAccount $account, string $periodKey = '2026-08'): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account, $periodKey): void {
        $ledger = app(CreditLedger::class);
        $ledger->grant(accountId: $account->id, amount: '1000.0000', periodKey: $periodKey);
        $ledger->purchase(
            accountId: $account->id,
            amount: '40.0000',
            referenceType: 'bil_invoices',
            referenceId: (string) Str::uuid7(),
        );
        $ledger->consume(
            accountId: $account->id,
            amount: '700.0000',
            referenceType: 'ai_tasks',
            referenceId: (string) Str::uuid7(),
        );
    });
}
