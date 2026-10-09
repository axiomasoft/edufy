<?php

declare(strict_types=1);

use Billing\Application\Grants\ResetGrants;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Detectors\DuplicatePlanGrantDetector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/../Grants/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 49', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(DuplicatePlanGrantDetector::class)->entryIds()))->toBe([]);
    });

    it('detector returns duplicate plan_grant rows for the same account period key', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school, balance: '100.0000');
        grantsAiCreditsEntitlement(account: $account, value: '500.0000');

        app(ResetGrants::class)->execute(periodKey: '2026-09');

        $firstId = (string) CreditEntry::query()
            ->where('account_id', $account->id)
            ->where('entry_type', CreditEntryType::PlanGrant->value)
            ->where('period_key', '2026-09')
            ->value('id');
        $secondId = (string) Str::uuid7();

        billingRunDetector(function () use ($account, $secondId): void {
            $tail = ledgerChainTail(accountId: $account->id);
            DB::statement('DROP INDEX IF EXISTS bil_credit_entries_plan_grant_period_uniq');
            DB::table('bil_credit_entries')->insert([
                'id' => $secondId,
                'account_id' => $account->id,
                'prev_entry_id' => $tail->id,
                'seq' => $tail->seq + 1,
                'delta' => '500.0000',
                'balance_after' => '600.0000',
                'entry_type' => CreditEntryType::PlanGrant->value,
                'period_key' => '2026-09',
                'created_at' => now()->addSecond(),
            ]);
        });

        $ids = billingRunDetector(fn () => app(DuplicatePlanGrantDetector::class)->entryIds());

        expect($ids)->toContain($firstId)
            ->and($ids)->toContain($secondId);
    });

    it('rejects a duplicate reset run via the plan_grant partial unique index', function (): void {
        $school = School::factory()->create();
        $account = grantsSchoolAccount(school: $school, balance: '100.0000');
        grantsAiCreditsEntitlement(account: $account, value: '500.0000');

        app(ResetGrants::class)->execute(periodKey: '2026-09');

        expect(fn () => app(ResetGrants::class)->execute(periodKey: '2026-09'))
            ->toThrow(UniqueConstraintViolationException::class)
            ->and(CreditEntry::query()
                ->where('account_id', $account->id)
                ->where('entry_type', CreditEntryType::PlanGrant->value)
                ->where('period_key', '2026-09')
                ->count())->toBe(1);
    });
});
