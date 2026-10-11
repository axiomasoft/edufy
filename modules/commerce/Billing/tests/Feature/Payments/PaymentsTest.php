<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use Billing\Application\Invoices\CancelInvoice;
use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Invoices\MarkInvoicePaid;
use Billing\Application\Invoices\SweepOverdueInvoices;
use Billing\Application\Payments\ConfirmPayment;
use Billing\Application\Payments\PaymentTransitionWriter;
use Billing\Application\Payments\RefundPayment;
use Billing\Application\Payments\RegisterPayment;
use Billing\Application\Topup\AutoTopupGuard;
use Billing\Application\Topup\RunAutoTopup;
use Billing\Application\Webhooks\ProcessWebhookEvent;
use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Contracts\CreditEntryType;
use Billing\Contracts\CreditGate;
use Billing\Contracts\CreditGateSubject;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingPayments');

beforeEach(function (): void {
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);
    paymentsSetPaymentDriver(driver: 'manual');
});

afterEach(function (): void {
    Mockery::close();
    app(TenantContext::class)->clear();
    paymentsSetPaymentDriver(driver: null);
});

describe('BillingPayments invoice FSM', function (): void {
    it('creates purchase on issued when postpaid invoicing is enabled', function (): void {
        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: true);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(),
        );

        expect(Invoice::query()->findOrFail($invoiceId)->status)->toBe(InvoiceStatus::Issued)
            ->and(CreditEntry::query()->where('reference_id', $invoiceId)->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1);
    });

    it('creates purchase on paid when postpaid invoicing is disabled', function (): void {
        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(),
        );

        expect(CreditEntry::query()->where('reference_id', $invoiceId)->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(0);

        app(MarkInvoicePaid::class)->execute(invoiceId: $invoiceId);

        expect(CreditEntry::query()->where('reference_id', $invoiceId)->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1);
    });

    it('creates a compensating adjustment when cancelling a postpaid issued invoice', function (): void {
        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: true);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(credits: '100.0000'),
        );

        app(CancelInvoice::class)->execute(invoiceId: $invoiceId);

        $purchase = CreditEntry::query()->where('reference_id', $invoiceId)->where('entry_type', CreditEntryType::Purchase->value)->first();
        $adjustment = CreditEntry::query()->where('reference_id', $invoiceId)->where('entry_type', CreditEntryType::Adjustment->value)->first();

        expect($purchase)->not->toBeNull()
            ->and($adjustment)->not->toBeNull()
            ->and((string) $adjustment->delta)->toBe('-100.0000')
            ->and(CreditEntry::query()->where('reference_id', $invoiceId)->count())->toBe(2);
    });

    it('marks overdue invoices via sweep job without revoking credits', function (): void {
        $school = School::factory()->create();
        $account = paymentsSchoolAccount(school: $school, balance: '0.0000');
        paymentsSetPostpaidInvoicing(school: $school, enabled: true);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(credits: '50.0000'),
            dueAt: now()->subDay()->toDateString(),
        );

        Invoice::query()->whereKey($invoiceId)->update(['due_at' => now()->subDay()->toDateString()]);

        expect(app(SweepOverdueInvoices::class)->execute())->toBe(1)
            ->and(Invoice::query()->findOrFail($invoiceId)->status)->toBe(InvoiceStatus::Overdue)
            ->and(CreditEntry::query()->where('account_id', $account->id)->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1);
    });

    it('assigns unique invoice numbers for many concurrent issues', function (): void {
        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);

        $numbers = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($school): array {
            $collected = [];
            foreach (range(1, 50) as $i) {
                $invoiceId = app(IssueInvoice::class)->execute(
                    schoolId: $school->id,
                    amount: '100.00',
                    items: paymentsCreditPackItems(credits: '10.0000', amount: '100.00'),
                );
                $collected[] = Invoice::query()->whereKey($invoiceId)->value('number');
            }

            return $collected;
        });

        expect($numbers)->toHaveCount(50)
            ->and(collect($numbers)->unique()->count())->toBe(50);
    });
});

describe('BillingPayments manual path', function (): void {
    it('completes manual purchase end-to-end', function (): void {
        $school = School::factory()->create();
        $account = paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(),
        );

        $paymentId = app(RegisterPayment::class)->execute(
            invoiceId: $invoiceId,
            provider: PaymentProvider::Manual,
        );

        app(ConfirmPayment::class)->execute(paymentId: $paymentId, succeeded: true);
        app(MarkInvoicePaid::class)->execute(invoiceId: $invoiceId);

        $account->refresh();

        expect(Payment::query()->findOrFail($paymentId)->status)->toBe(PaymentStatus::Succeeded)
            ->and(Invoice::query()->findOrFail($invoiceId)->status)->toBe(InvoiceStatus::Paid)
            ->and((string) $account->balance)->toBe('500.0000');
    });

    it('completes a prepaid purchase when webhook replays a succeeded payment with an issued invoice', function (): void {
        paymentsSetPaymentDriver(driver: 'fake');
        $school = School::factory()->create();
        $account = paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(),
        );

        $externalId = (string) Str::uuid7();
        $paymentId = app(RegisterPayment::class)->execute(
            invoiceId: $invoiceId,
            provider: PaymentProvider::Yookassa,
            externalId: $externalId,
        );

        app(ConfirmPayment::class)->execute(paymentId: $paymentId, succeeded: true);

        $received = app(ReceiveProviderWebhook::class)->execute(
            provider: 'yookassa',
            headers: [],
            payload: [
                'external_event_id' => 'evt_payment_recovery',
                'event_type' => 'payment.succeeded',
                'external_payment_id' => $externalId,
            ],
        );

        app(ProcessWebhookEvent::class)->execute(webhookId: (string) $received['webhook_id']);
        $account->refresh();

        expect(Payment::query()->findOrFail($paymentId)->status)->toBe(PaymentStatus::Succeeded)
            ->and(Invoice::query()->findOrFail($invoiceId)->status)->toBe(InvoiceStatus::Paid)
            ->and((string) $account->balance)->toBe('500.0000')
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1);
    });
});

describe('BillingPayments refund atomicity', function (): void {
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
});

describe('BillingPayments auto-topup', function (): void {
    it('does not run when platform auto_topup_allowed is disabled', function (): void {
        $school = School::factory()->create();
        $account = paymentsSchoolAccount(school: $school, balance: '5.0000', autoTopup: [
            'enabled' => true,
            'threshold' => '10.0000',
            'package_credits' => '100.0000',
            'package_amount' => '500.00',
            'provider' => 'manual',
        ]);
        paymentsSetAutoTopupAllowed(school: $school, allowed: false);

        expect(app(RunAutoTopup::class)->execute(accountId: $account->id))->toBeNull()
            ->and(Payment::query()->count())->toBe(0);
    });

    it('creates only one payment when a pending auto-topup is already in flight', function (): void {
        $school = School::factory()->create();
        $account = paymentsSchoolAccount(school: $school, balance: '5.0000', autoTopup: [
            'enabled' => true,
            'threshold' => '10.0000',
            'package_credits' => '100.0000',
            'package_amount' => '500.00',
            'provider' => 'manual',
        ]);
        paymentsSetAutoTopupAllowed(school: $school, allowed: true);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '500.00',
            items: paymentsCreditPackItems(credits: '100.0000', amount: '500.00'),
        );

        app(RegisterPayment::class)->execute(
            invoiceId: $invoiceId,
            provider: PaymentProvider::Manual,
            autoTopup: true,
        );

        expect(app(AutoTopupGuard::class)->hasInflightAutoTopup(account: $account->refresh()))->toBeTrue()
            ->and(app(RunAutoTopup::class)->execute(accountId: $account->id))->toBeNull()
            ->and(Payment::query()->count())->toBe(1);
    });
});

describe('BillingPayments overdue gate', function (): void {
    it('blocks new ai runs when overdue policy is block_new_ai', function (): void {
        $school = School::factory()->create();
        $account = paymentsSchoolAccount(school: $school, balance: '100.0000');
        paymentsSetOverduePolicy(policy: 'block_new_ai');

        DB::table('bil_invoices')->insert([
            'id' => (string) Str::uuid7(),
            'customer_type' => $account->holder_type,
            'customer_id' => $account->holder_id,
            'number' => '2026-000001',
            'status' => InvoiceStatus::Overdue->value,
            'amount' => '100.00',
            'currency' => 'RUB',
            'items' => json_encode([], JSON_THROW_ON_ERROR),
            'due_at' => now()->subDay()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $decision = app(TenantContext::class)->runFor(TenantKey::platform(),
            fn () => app(CreditGate::class)->reserve(
                subject: new CreditGateSubject(schoolId: $school->id),
                agentCode: 'recommendations',
                estimate: '1.0000',
            ),
        );

        expect($decision->isDenied())->toBeTrue()
            ->and($decision->reason)->toBe('overdue_invoice');
    });
});
