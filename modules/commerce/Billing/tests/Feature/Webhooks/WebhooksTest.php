<?php

declare(strict_types=1);

use Billing\Application\Invoices\InvoiceTransitionWriter;
use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Invoices\MarkInvoicePaid;
use Billing\Application\Payments\ConfirmPayment;
use Billing\Application\Payments\RegisterPayment;
use Billing\Application\Webhooks\PermanentWebhookException;
use Billing\Application\Webhooks\ProcessWebhookEvent;
use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Application\Webhooks\RetryableWebhookException;
use Billing\Application\Webhooks\WebhookProcessingObserver;
use Billing\Contracts\CreditEntryType;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\Enums\WebhookStatus;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Domain\Models\PaymentWebhook;
use Billing\Presentation\Console\ProcessWebhooksCommand;
use Billing\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingWebhooks');

beforeEach(function (): void {
    seedBillingLedger();
    paymentsSetPaymentDriver(driver: 'fake');
    config(['billing.webhook.backoff_base_seconds' => 0]);
    app(WebhookProcessingObserver::class)->reset();
});

afterEach(function (): void {
    Mockery::close();
    app(WebhookProcessingObserver::class)->reset();
    app(TenantContext::class)->clear();
    paymentsSetPaymentDriver(driver: null);
});

// YooKassa and ATOL use Billium callback custody. SBP exercises the legacy inbox.
describe('BillingWebhooks inbox', function (): void {
    it('accepts duplicate webhook delivery once in inbox and once in purchase', function (): void {
        $school = SchoolRef::create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(),
        );

        $externalId = (string) Str::uuid7();
        $paymentId = app(RegisterPayment::class)->execute(
            invoiceId: $invoiceId,
            provider: PaymentProvider::Sbp,
            externalId: $externalId,
        );

        $payload = [
            'external_event_id' => 'evt_duplicate_1',
            'event_type' => 'payment.succeeded',
            'external_payment_id' => $externalId,
        ];

        /** @var ServiceTestCase $this */
        $first = $this->postJson('/billing/webhooks/sbp', $payload);
        $second = $this->postJson('/billing/webhooks/sbp', $payload);

        expect($first->status())->toBe(200)
            ->and($second->status())->toBe(200)
            ->and($first->json('duplicate'))->toBeFalse()
            ->and($second->json('duplicate'))->toBeTrue()
            ->and(PaymentWebhook::query()->count())->toBe(1);

        app(ProcessWebhookEvent::class)->execute(
            webhookId: (string) PaymentWebhook::query()->value('id'),
        );

        expect(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1)
            ->and(Payment::query()->findOrFail($paymentId)->status->value)->toBe('succeeded');

        $retry = $this->postJson('/billing/webhooks/sbp', $payload);
        app(ProcessWebhookEvent::class)->execute(
            webhookId: (string) PaymentWebhook::query()->value('id'),
        );

        expect($retry->status())->toBe(200)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1);
    });

    it('rejects webhook intake when payment driver is empty', function (): void {
        paymentsSetPaymentDriver(driver: null);

        /** @var ServiceTestCase $this */
        $response = $this->postJson('/billing/webhooks/sbp', [
            'external_event_id' => 'evt_reject',
            'event_type' => 'payment.succeeded',
            'external_payment_id' => 'pay_1',
        ]);

        expect($response->status())->toBe(503)
            ->and(PaymentWebhook::query()->count())->toBe(0);
    });
});

describe('BillingWebhooks receive action', function (): void {
    it('returns duplicate=true for repeated provider events via unique constraint', function (): void {
        $receive = app(ReceiveProviderWebhook::class);

        $first = $receive->execute(
            provider: 'yookassa',
            headers: [],
            payload: [
                'external_event_id' => 'evt_action_dup',
                'event_type' => 'payment.succeeded',
            ],
        );

        $second = $receive->execute(
            provider: 'yookassa',
            headers: [],
            payload: [
                'external_event_id' => 'evt_action_dup',
                'event_type' => 'payment.succeeded',
            ],
        );

        expect($first['duplicate'])->toBeFalse()
            ->and($second['duplicate'])->toBeTrue()
            ->and(PaymentWebhook::query()->count())->toBe(1);
    });
});

describe('BillingWebhooks atomicity and recovery', function (): void {
    it('keeps payment and refund webhook effects distinct and replayable', function (string $event, PaymentStatus $expected, bool $settled): void {
        $fixture = webhooksPrepaidPurchase();
        if ($settled) {
            app(ProcessWebhookEvent::class)->execute(webhookId: webhooksReceiveSucceeded($fixture['external_id']));
        }
        $received = app(ReceiveProviderWebhook::class)->execute(provider: 'yookassa', headers: [], payload: [
            'external_event_id' => 'evt_kind_'.$event,
            'event_type' => $event,
            'external_payment_id' => $fixture['external_id'],
        ]);
        $action = app(ProcessWebhookEvent::class);
        $action->execute(webhookId: $received['webhook_id']);
        $action->execute(webhookId: $received['webhook_id']);

        expect(Payment::query()->findOrFail($fixture['payment_id'])->status)->toBe($expected)
            ->and(PaymentWebhook::query()->findOrFail($received['webhook_id'])->status)->toBe(WebhookStatus::Processed)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe($settled || $event === 'payment.succeeded' ? 1 : 0)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Refund->value)->count())->toBe($settled ? 1 : 0);
        $balance = app(CreditAccount::class)->newQuery()->where('holder_id', $fixture['school']->id)->sole()->balance;
        expect(bccomp((string) $balance, $event === 'payment.succeeded' ? '500.0000' : '0.0000', 4))->toBe(0);
    })->with([
        'payment succeeds' => ['payment.succeeded', PaymentStatus::Succeeded, false],
        'payment fails' => ['payment.failed', PaymentStatus::Failed, false],
        'legacy payment refund' => ['payment.refunded', PaymentStatus::Refunded, true],
        'refund succeeds' => ['refund.succeeded', PaymentStatus::Refunded, true],
        'refund never purchases pending payment' => ['refund.succeeded', PaymentStatus::Pending, false],
    ]);

    it('recovers a succeeded payment with an unfinished invoice', function (): void {
        $fixture = webhooksPrepaidPurchase();

        app(ConfirmPayment::class)->execute(paymentId: $fixture['payment_id'], succeeded: true);

        expect(Payment::query()->findOrFail($fixture['payment_id'])->status)->toBe(PaymentStatus::Succeeded)
            ->and(Invoice::query()->findOrFail($fixture['invoice_id'])->status)->toBe(InvoiceStatus::Issued)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(0);

        $webhookId = webhooksReceiveSucceeded(externalPaymentId: $fixture['external_id']);
        app(ProcessWebhookEvent::class)->execute(webhookId: $webhookId);

        expect(Payment::query()->findOrFail($fixture['payment_id'])->status)->toBe(PaymentStatus::Succeeded)
            ->and(Invoice::query()->findOrFail($fixture['invoice_id'])->status)->toBe(InvoiceStatus::Paid)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1)
            ->and(PaymentWebhook::query()->findOrFail($webhookId)->status)->toBe(WebhookStatus::Processed);
    });

    it('retries an early webhook after the local payment appears', function (): void {
        $fixture = webhooksPrepaidPurchase();
        $webhookId = webhooksReceiveSucceeded(externalPaymentId: 'missing-'.$fixture['external_id'], eventId: 'evt_early');

        expect(fn () => app(ProcessWebhookEvent::class)->execute(webhookId: $webhookId))
            ->toThrow(RetryableWebhookException::class);

        $webhook = PaymentWebhook::query()->findOrFail($webhookId);
        expect($webhook->status)->toBe(WebhookStatus::Retryable)
            ->and($webhook->attempt_count)->toBe(1)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(0);

        Payment::query()->whereKey($fixture['payment_id'])->update(['external_id' => 'missing-'.$fixture['external_id']]);

        app(ProcessWebhookEvent::class)->execute(webhookId: $webhookId);

        expect(PaymentWebhook::query()->findOrFail($webhookId)->status)->toBe(WebhookStatus::Processed)
            ->and(Invoice::query()->findOrFail($fixture['invoice_id'])->status)->toBe(InvoiceStatus::Paid)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1);
    });

    it('does not requeue a permanent invalid webhook', function (): void {
        $receive = app(ReceiveProviderWebhook::class)->execute(
            provider: 'yookassa',
            headers: [],
            payload: [
                'external_event_id' => 'evt_permanent_invalid',
                'event_type' => 'invoice.voided',
                'external_payment_id' => 'pay_unused',
            ],
        );

        expect(fn () => app(ProcessWebhookEvent::class)->execute(webhookId: (string) $receive['webhook_id']))
            ->toThrow(PermanentWebhookException::class);

        $webhook = PaymentWebhook::query()->findOrFail($receive['webhook_id']);
        expect($webhook->status)->toBe(WebhookStatus::Failed)
            ->and($webhook->attempt_count)->toBe(1);

        Artisan::call(ProcessWebhooksCommand::class);

        expect(PaymentWebhook::query()->findOrFail($receive['webhook_id'])->status)->toBe(WebhookStatus::Failed)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(0);
    });

    it('promotes exhausted retryable failures to terminal failed', function (): void {
        config(['billing.webhook.max_attempts' => 1]);
        $webhookId = webhooksReceiveSucceeded(externalPaymentId: 'never-registered', eventId: 'evt_exhausted');

        expect(fn () => app(ProcessWebhookEvent::class)->execute(webhookId: $webhookId))
            ->toThrow(RetryableWebhookException::class);

        $webhook = PaymentWebhook::query()->findOrFail($webhookId);
        expect($webhook->status)->toBe(WebhookStatus::Failed)
            ->and($webhook->attempt_count)->toBe(1);

        Artisan::call(ProcessWebhooksCommand::class);

        expect(PaymentWebhook::query()->findOrFail($webhookId)->status)->toBe(WebhookStatus::Failed);
    });

    foreach (['payment', 'invoice', 'processed'] as $step) {
        it("rolls back the financial unit when a fault is injected after {$step}", function () use ($step): void {
            $fixture = webhooksPrepaidPurchase();
            $webhookId = webhooksReceiveSucceeded(externalPaymentId: $fixture['external_id'], eventId: 'evt_fault_'.$step);

            app(WebhookProcessingObserver::class)->failAt(
                step: $step,
                error: new RuntimeException('forced '.$step.' fault'),
            );

            expect(fn () => app(ProcessWebhookEvent::class)->execute(webhookId: $webhookId))
                ->toThrow(RuntimeException::class, 'forced '.$step.' fault');

            expect(Payment::query()->findOrFail($fixture['payment_id'])->status)->toBe(PaymentStatus::Pending)
                ->and(Invoice::query()->findOrFail($fixture['invoice_id'])->status)->toBe(InvoiceStatus::Issued)
                ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(0)
                ->and(PaymentWebhook::query()->findOrFail($webhookId)->status)->toBe(WebhookStatus::Retryable);

            app(WebhookProcessingObserver::class)->reset();
            app(ProcessWebhookEvent::class)->execute(webhookId: $webhookId);

            expect(Payment::query()->findOrFail($fixture['payment_id'])->status)->toBe(PaymentStatus::Succeeded)
                ->and(Invoice::query()->findOrFail($fixture['invoice_id'])->status)->toBe(InvoiceStatus::Paid)
                ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1)
                ->and(PaymentWebhook::query()->findOrFail($webhookId)->status)->toBe(WebhookStatus::Processed);
        });
    }

    it('rolls back the financial unit when ledger purchase fails after payment confirm', function (): void {
        $fixture = webhooksPrepaidPurchase();
        $webhookId = webhooksReceiveSucceeded(externalPaymentId: $fixture['external_id'], eventId: 'evt_fault_ledger');

        $ledger = Mockery::mock(CreditLedger::class);
        $ledger->shouldReceive('purchase')->once()->andThrow(new RuntimeException('forced ledger failure'));
        app()->instance(CreditLedger::class, $ledger);
        app()->forgetInstance(InvoiceTransitionWriter::class);
        app()->forgetInstance(MarkInvoicePaid::class);
        app()->forgetInstance(ProcessWebhookEvent::class);

        expect(fn () => app(ProcessWebhookEvent::class)->execute(webhookId: $webhookId))
            ->toThrow(RuntimeException::class, 'forced ledger failure');

        expect(Payment::query()->findOrFail($fixture['payment_id'])->status)->toBe(PaymentStatus::Pending)
            ->and(Invoice::query()->findOrFail($fixture['invoice_id'])->status)->toBe(InvoiceStatus::Issued)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(0)
            ->and(PaymentWebhook::query()->findOrFail($webhookId)->status)->toBe(WebhookStatus::Retryable);

        app()->forgetInstance(CreditLedger::class);
        app()->forgetInstance(InvoiceTransitionWriter::class);
        app()->forgetInstance(MarkInvoicePaid::class);
        app()->forgetInstance(ProcessWebhookEvent::class);

        app(ProcessWebhookEvent::class)->execute(webhookId: $webhookId);

        expect(Payment::query()->findOrFail($fixture['payment_id'])->status)->toBe(PaymentStatus::Succeeded)
            ->and(Invoice::query()->findOrFail($fixture['invoice_id'])->status)->toBe(InvoiceStatus::Paid)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1)
            ->and(PaymentWebhook::query()->findOrFail($webhookId)->status)->toBe(WebhookStatus::Processed);
    });
});
