<?php

declare(strict_types=1);

use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Invoices\SweepOverdueInvoices;
use Billing\Contracts\CreditEntryType;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Infrastructure\Detectors\IssuedPurchaseWhenPrepaidDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/../Payments/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 51', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(IssuedPurchaseWhenPrepaidDetector::class)->invoiceIds()))->toBe([]);
    });

    it('detector returns issued invoices that already have a purchase entry', function (): void {
        $school = School::factory()->create();
        $account = paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(),
        );

        billingRunDetector(function () use ($account, $invoiceId): void {
            app(CreditLedger::class)->purchase(
                accountId: $account->id,
                amount: '50.0000',
                referenceType: (new Invoice)->getMorphClass(),
                referenceId: $invoiceId,
            );
        });

        expect(billingRunDetector(fn () => app(IssuedPurchaseWhenPrepaidDetector::class)->invoiceIds()))->toBe([$invoiceId]);
    });

    it('does not create purchase on issued when postpaid invoicing is disabled', function (): void {
        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(),
        );

        expect(CreditEntry::query()->where('reference_id', $invoiceId)->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(0);
    });

    it('does not add negative debt adjustments when an invoice becomes overdue', function (): void {
        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: true);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(credits: '50.0000'),
            dueAt: now()->subDay()->toDateString(),
        );

        Invoice::query()->whereKey($invoiceId)->update([
            'due_at' => now()->subDay()->toDateString(),
        ]);

        expect(app(SweepOverdueInvoices::class)->execute())->toBe(1)
            ->and(Invoice::query()->findOrFail($invoiceId)->status)->toBe(InvoiceStatus::Overdue)
            ->and(CreditEntry::query()->where('reference_id', $invoiceId)->where('entry_type', CreditEntryType::Adjustment->value)->count())->toBe(0);
    });
});
