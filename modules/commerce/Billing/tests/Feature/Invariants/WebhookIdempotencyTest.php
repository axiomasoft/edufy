<?php

declare(strict_types=1);

use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Payments\RegisterPayment;
use Billing\Application\Webhooks\ProcessWebhookEvent;
use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Application\Webhooks\WebhookProcessingObserver;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Payment;
use Billing\Domain\Models\PaymentWebhook;
use Billing\Infrastructure\Detectors\DuplicateWebhookInboxDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/../Payments/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
    paymentsSetPaymentDriver(driver: 'fake');
    config(['billing.webhook.backoff_base_seconds' => 0]);
    app(WebhookProcessingObserver::class)->reset();
});

afterEach(function (): void {
    app(WebhookProcessingObserver::class)->reset();
    app(TenantContext::class)->clear();
    paymentsSetPaymentDriver(driver: null);
});

describe('BillingInvariants webhook idempotency D110', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(DuplicateWebhookInboxDetector::class)->webhookIds()))->toBe([]);
    });

    it('accepts duplicate webhook delivery once in inbox and once in purchase', function (): void {
        $school = School::factory()->create();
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
            provider: PaymentProvider::Yookassa,
            externalId: $externalId,
        );

        $payload = [
            'external_event_id' => 'evt_duplicate_invariant',
            'event_type' => 'payment.succeeded',
            'external_payment_id' => $externalId,
        ];

        $first = app(ReceiveProviderWebhook::class)->execute(
            provider: 'yookassa',
            headers: [],
            payload: $payload,
        );
        $second = app(ReceiveProviderWebhook::class)->execute(
            provider: 'yookassa',
            headers: [],
            payload: $payload,
        );

        expect($first['duplicate'])->toBeFalse()
            ->and($second['duplicate'])->toBeTrue()
            ->and(PaymentWebhook::query()->count())->toBe(1)
            ->and(billingRunDetector(fn () => app(DuplicateWebhookInboxDetector::class)->webhookIds()))->toBe([]);

        app(ProcessWebhookEvent::class)->execute(
            webhookId: (string) PaymentWebhook::query()->value('id'),
        );

        expect(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1)
            ->and(Payment::query()->findOrFail($paymentId)->status->value)->toBe('succeeded');

        app(ProcessWebhookEvent::class)->execute(
            webhookId: (string) PaymentWebhook::query()->value('id'),
        );

        expect(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1);
    });

    it('keeps a single purchase after a retryable fault and owner replay', function (): void {
        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(),
        );

        $externalId = (string) Str::uuid7();
        app(RegisterPayment::class)->execute(
            invoiceId: $invoiceId,
            provider: PaymentProvider::Yookassa,
            externalId: $externalId,
        );

        $received = app(ReceiveProviderWebhook::class)->execute(
            provider: 'yookassa',
            headers: [],
            payload: [
                'external_event_id' => 'evt_fault_replay',
                'event_type' => 'payment.succeeded',
                'external_payment_id' => $externalId,
            ],
        );

        app(WebhookProcessingObserver::class)->failAt(
            step: 'processed',
            error: new RuntimeException('forced processed fault'),
        );

        expect(fn () => app(ProcessWebhookEvent::class)->execute(webhookId: (string) $received['webhook_id']))
            ->toThrow(RuntimeException::class);

        expect(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(0);

        app(WebhookProcessingObserver::class)->reset();
        app(ProcessWebhookEvent::class)->execute(webhookId: (string) $received['webhook_id']);
        app(ProcessWebhookEvent::class)->execute(webhookId: (string) $received['webhook_id']);

        expect(CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count())->toBe(1)
            ->and(billingRunDetector(fn () => app(DuplicateWebhookInboxDetector::class)->webhookIds()))->toBe([]);
    });
});
