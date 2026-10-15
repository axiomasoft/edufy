<?php

declare(strict_types=1);

use Billing\Application\Ledger\ManualLedgerAuthority;
use Billing\Contracts\CreditLedger;
use Billing\Infrastructure\Detectors\ManualEntryViolationDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Tests\Support\AuditTrail;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
    AuditTrail::bind();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 52', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(ManualEntryViolationDetector::class)->entryIds()))->toBe([]);
    });

    it('detector returns adjustment rows without a comment', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        $entryId = (string) Str::uuid7();

        billingRunDetector(function () use ($account, $entryId): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '10.0000', periodKey: '2026-09');
            $tail = ledgerChainTail(accountId: $account->id);
            DB::table('bil_credit_entries')->insert([
                'id' => $entryId,
                'account_id' => $account->id,
                'prev_entry_id' => $tail->id,
                'seq' => $tail->seq + 1,
                'delta' => '-1.0000',
                'balance_after' => '9.0000',
                'entry_type' => 'adjustment',
                'comment' => null,
                'created_at' => now()->addSecond(),
            ]);
        });

        expect(billingRunDetector(fn () => app(ManualEntryViolationDetector::class)->entryIds()))->toBe([$entryId]);
    });

    it('rejects adjustment writes without a comment through CreditLedger', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        billingRunDetector(fn () => app(CreditLedger::class)->grant(accountId: $account->id, amount: '10.0000', periodKey: '2026-09'));

        expect(fn () => billingRunDetector(fn () => app(CreditLedger::class)->adjustment(
            accountId: $account->id,
            delta: '-1.0000',
            comment: '',
        )))->toThrow(LogicException::class, 'Adjustment comment is required.');
    });

    it('denies school-role actors and writes an audit record', function (): void {
        // C4.1: the actor is an opaque Identity user id; Billing never reads the users table.
        $actorId = (string) Str::uuid7();

        expect(fn () => billingRunDetector(fn () => app(ManualLedgerAuthority::class)->assertPlatformActor(
            isPlatformAdmin: false,
            actorId: $actorId,
            action: 'billing.ledger.manual_write',
        )))->toThrow(LogicException::class, 'Manual ledger writes require a platform role.');

        expect(billingRunDetector(
            fn (): int => AuditTrail::count('billing.ledger.manual_write.denied'),
        ))->toBe(1);
    });
});
