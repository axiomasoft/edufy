<?php

declare(strict_types=1);

use Billing\Application\Grants\ResetGrants;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Detectors\GrantExpiryOverburnDetector;
use Billing\Tests\Support\SchoolRef;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Grants/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 47', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(GrantExpiryOverburnDetector::class)->entryIds()))->toBe([]);
    });

    it('detector returns expiry rows that burned more than the grant remainder', function (): void {
        $school = SchoolRef::create();
        $account = grantsSchoolAccount(school: $school, balance: '340.0000');
        grantsAiCreditsEntitlement(account: $account, value: '1000.0000');
        grantsSeedCanonVariantB(account: $account, periodKey: '2026-08');

        app(ResetGrants::class)->execute(periodKey: '2026-09');

        $expiryId = (string) Str::uuid7();

        billingRunDetector(function () use ($account, $expiryId): void {
            $tail = ledgerChainTail(accountId: $account->id);
            DB::table('bil_credit_entries')->insert([
                'id' => $expiryId,
                'account_id' => $account->id,
                'prev_entry_id' => $tail->id,
                'seq' => $tail->seq + 1,
                'delta' => '-500.0000',
                'balance_after' => '0.0000',
                'entry_type' => CreditEntryType::Expiry->value,
                'period_key' => '2026-08',
                'created_at' => now()->addSecond(),
            ]);
        });

        expect(billingRunDetector(fn () => app(GrantExpiryOverburnDetector::class)->entryIds()))->toBe([$expiryId]);
    });

    it('does not burn purchased credits when rollover is none', function (): void {
        $frozen = CarbonImmutable::parse('2026-10-31 11:25:17', 'UTC');
        CarbonImmutable::setTestNow($frozen);
        Carbon::setTestNow($frozen);

        try {
            $school = SchoolRef::create();
            $account = grantsSchoolAccount(school: $school, balance: '0.0000');
            grantsAiCreditsEntitlement(account: $account, value: '1000.0000');
            grantsSeedCanonVariantB(account: $account, periodKey: '2026-08');

            app(ResetGrants::class)->execute(periodKey: '2026-09');

            $expiry = CreditEntry::query()
                ->where('account_id', $account->id)
                ->where('entry_type', CreditEntryType::Expiry->value)
                ->first();

            expect($expiry)->not->toBeNull()
                ->and((string) $expiry->delta)->toBe('-300.0000')
                ->and(CreditEntry::query()->where('account_id', $account->id)->where('entry_type', CreditEntryType::Purchase->value)->exists())->toBeTrue();
        } finally {
            CarbonImmutable::setTestNow();
            Carbon::setTestNow();
        }
    });
});
