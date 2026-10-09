<?php

declare(strict_types=1);

use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Invoices\MarkInvoicePaid;
use Billing\Application\Payments\ConfirmPayment;
use Billing\Application\Payments\PaymentTransitionWriter;
use Billing\Application\Payments\RefundPayment;
use Billing\Application\Payments\RegisterPayment;
use Billing\Application\Webhooks\ProcessWebhookEvent;
use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Contracts\CreditEntryType;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Payment;
use Billing\Infrastructure\Detectors\RefundedPaymentWithoutLedgerDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/../Payments/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
    paymentsSetPaymentDriver(driver: 'manual');
});

afterEach(function (): void {
    Mockery::close();
    app(TenantContext::class)->clear();
    paymentsSetPaymentDriver(driver: null);
});

describe('BillingInvariants refund rule D111', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(RefundedPaymentWithoutLedgerDetector::class)->paymentIds()))->toBe([]);
    });

    it('detector returns refunded payments without a refund ledger entry', function (): void {
        $school = School::factory()->create();
        $account = paymentsSchoolAccount(school: $school);
        $paymentId = (string) Str::uuid7();

        billingRunDetector(function () use ($account, $paymentId): void {
            DB::table('bil_payments')->insert([
                'id' => $paymentId,
                'invoice_id' => null,
                'customer_type' => $account->holder_type,
                'customer_id' => $account->holder_id,
                'provider' => PaymentProvider::Manual->value,
                'amount' => '100.00',
                'currency' => 'RUB',
                'status' => PaymentStatus::Refunded->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        expect(billingRunDetector(fn () => app(RefundedPaymentWithoutLedgerDetector::class)->paymentIds()))->toBe([$paymentId]);
    });

    it('rolls back payment refund transition when ledger write fails', function (): void {
        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(credits: '25.0000'),
        );

        $paymentId = app(RegisterPayment::class)->execute(
            invoiceId: $invoiceId,
            provider: PaymentProvider::Manual,
        );

        app(ConfirmPayment::class)->execute(paymentId: $paymentId, succeeded: true);
        app(MarkInvoicePaid::class)->execute(invoiceId: $invoiceId);

        $ledger = Mockery::mock(CreditLedger::class);
        $ledger->shouldReceive('refund')->once()->andThrow(new LogicException('forced refund failure'));
        app()->instance(CreditLedger::class, $ledger);
        app()->instance(PaymentTransitionWriter::class, new PaymentTransitionWriter(ledger: $ledger));
        app()->forgetInstance(RefundPayment::class);

        expect(fn () => app(RefundPayment::class)->execute(paymentId: $paymentId))
            ->toThrow(LogicException::class, 'forced refund failure')
            ->and(Payment::query()->findOrFail($paymentId)->status)->toBe(PaymentStatus::Succeeded)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Refund->value)->count())->toBe(0);
    });

    it('refunds once through the webhook unit and ignores a second delivery', function (): void {
        paymentsSetPaymentDriver(driver: 'fake');

        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(credits: '25.0000'),
        );

        $externalId = (string) Str::uuid7();
        $paymentId = app(RegisterPayment::class)->execute(
            invoiceId: $invoiceId,
            provider: PaymentProvider::Yookassa,
            externalId: $externalId,
        );

        app(ConfirmPayment::class)->execute(paymentId: $paymentId, succeeded: true);
        app(MarkInvoicePaid::class)->execute(invoiceId: $invoiceId);

        $received = app(ReceiveProviderWebhook::class)->execute(
            provider: 'yookassa',
            headers: [],
            payload: [
                'external_event_id' => 'evt_refund_once',
                'event_type' => 'payment.refunded',
                'external_payment_id' => $externalId,
            ],
        );

        app(ProcessWebhookEvent::class)->execute(webhookId: (string) $received['webhook_id']);
        app(ProcessWebhookEvent::class)->execute(webhookId: (string) $received['webhook_id']);

        expect(Payment::query()->findOrFail($paymentId)->status)->toBe(PaymentStatus::Refunded)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Refund->value)->count())->toBe(1)
            ->and(billingRunDetector(fn () => app(RefundedPaymentWithoutLedgerDetector::class)->paymentIds()))->toBe([]);
    });
});
