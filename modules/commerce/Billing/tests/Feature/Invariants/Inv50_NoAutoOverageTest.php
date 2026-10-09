<?php

declare(strict_types=1);

use Billing\Contracts\CreditEntryType;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditEntry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 50', function (): void {
    it('detector contract: only purchase and plan_grant paths create positive non-grant credits', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        billingRunDetector(function () use ($account): void {
            $ledger = app(CreditLedger::class);
            $ledger->grant(accountId: $account->id, amount: '100.0000', periodKey: '2026-09');
            $ledger->purchase(
                accountId: $account->id,
                amount: '25.0000',
                referenceType: 'bil_invoices',
                referenceId: (string) Str::uuid7(),
            );
        });

        $positiveTypes = CreditEntry::query()
            ->where('account_id', $account->id)
            ->where('delta', '>', 0)
            ->pluck('entry_type')
            ->map(fn (CreditEntryType $type): string => $type->value)
            ->unique()
            ->values()
            ->all();

        expect($positiveTypes)->toEqualCanonicalizing([
            CreditEntryType::PlanGrant->value,
            CreditEntryType::Purchase->value,
        ]);
    });

    it('keeps billing source free of auto-overage code paths', function (): void {
        $violations = [];
        foreach (File::allFiles(base_path('modules/commerce/Billing/src')) as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Infrastructure/Detectors/')) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (! is_string($source)) {
                continue;
            }
            if (preg_match('/\b(auto_overage|feature_usages)\b/i', $source) === 1) {
                $violations[] = $file->getRelativePathname();
            }
        }

        expect($violations)->toBeEmpty('Billing must not contain auto-overage code paths: '.implode(', ', $violations));
    });
});
