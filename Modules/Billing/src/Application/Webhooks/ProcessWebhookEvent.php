<?php

declare(strict_types=1);

namespace Billing\Application\Webhooks;

use Billing\Application\Invoices\MarkInvoicePaid;
use Billing\Application\Payments\ConfirmPayment;
use Billing\Application\Payments\RefundPayment;
use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\Enums\WebhookStatus;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Domain\Models\PaymentWebhook;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Edufy\Kernel\Tenancy\TenantContext;
use Throwable;

final readonly class ProcessWebhookEvent
{
    public function __construct(
        private ConfirmPayment|false|null $confirmPayment = null,
        private MarkInvoicePaid|false|null $markInvoicePaid = null,
        private RefundPayment|false|null $refundPayment = null,
        private TenantContext|false|null $tenant = null,
        private WebhookProcessingObserver|false|null $observer = null,
    ) {}

    public function execute(string $webhookId): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.webhooks.processwebhookevent.execute');
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use ($webhookId): void {
            try {
                DB::transaction(function () use ($webhookId): void {
                    $webhook = PaymentWebhook::query()->lockForUpdate()->findOrFail($webhookId);

                    if ($webhook->status === WebhookStatus::Processed) {
                        return;
                    }

                    $this->dispatch(webhook: $webhook);
                    \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->observer, \Billing\Application\Webhooks\WebhookProcessingObserver::class)->afterStep(step: 'processed');
                    $this->markProcessed(webhook: $webhook);
                });
            } catch (Throwable $exception) {
                $this->recordFailure(webhookId: $webhookId, error: $exception);

                throw $exception;
            }
        });
    }

    private function dispatch(PaymentWebhook $webhook): void
    {
        $payload = $webhook->payload;
        $eventType = is_string($payload['event_type'] ?? null)
            ? $payload['event_type']
            : (is_string($payload['event'] ?? null) ? $payload['event'] : '');

        $externalPaymentId = is_string($payload['external_payment_id'] ?? null)
            ? $payload['external_payment_id']
            : (is_string($payload['payment_id'] ?? null) ? $payload['payment_id'] : null);

        if ($externalPaymentId === null || $externalPaymentId === '') {
            throw new PermanentWebhookException('Webhook payload must include external payment id.');
        }

        $kind = $this->eventKind(eventType: $eventType);
        if ($kind === null) {
            throw new PermanentWebhookException("Unsupported webhook event type [{$eventType}].");
        }

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.webhooks.processwebhookevent.dispatch');
        $payment = Payment::query()
            ->where('provider', $webhook->provider)
            ->where('external_id', $externalPaymentId)
            ->lockForUpdate()
            ->first();

        if ($payment === null) {
            throw new RetryableWebhookException('Payment row not found for webhook event.');
        }

        $paymentId = $this->paymentId(payment: $payment);

        if ($kind === 'succeeded') {
            $this->applySucceeded(payment: $payment);

            return;
        }

        if ($kind === 'failed') {
            if ($payment->status === PaymentStatus::Pending) {
                \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->confirmPayment, \Billing\Application\Payments\ConfirmPayment::class)->execute(paymentId: $paymentId, succeeded: false);
            }

            return;
        }

        if ($payment->status === PaymentStatus::Succeeded) {
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->refundPayment, \Billing\Application\Payments\RefundPayment::class)->execute(paymentId: $paymentId);
        }
    }

    private function eventKind(string $eventType): ?string
    {
        if (str_contains($eventType, 'succeeded') || $eventType === 'payment.succeeded') {
            return 'succeeded';
        }

        if (str_contains($eventType, 'failed') || $eventType === 'payment.failed') {
            return 'failed';
        }

        if (str_contains($eventType, 'refunded') || $eventType === 'payment.refunded') {
            return 'refunded';
        }

        return null;
    }

    private function applySucceeded(Payment $payment): void
    {
        $paymentId = $this->paymentId(payment: $payment);

        if ($payment->status === PaymentStatus::Pending) {
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->confirmPayment, \Billing\Application\Payments\ConfirmPayment::class)->execute(paymentId: $paymentId, succeeded: true);
            $payment->refresh();
        } elseif (in_array($payment->status, [PaymentStatus::Failed, PaymentStatus::Refunded], true)) {
            throw new PermanentWebhookException('Succeeded webhook cannot apply to a '.$payment->status->value.' payment.');
        }

        app()->instance('billing.webhook.current_payment_id', $paymentId);
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->observer, \Billing\Application\Webhooks\WebhookProcessingObserver::class)->afterStep(step: 'payment');
        app()->forgetInstance('billing.webhook.current_payment_id');

        $invoiceId = $payment->getAttribute('invoice_id');
        if (! is_string($invoiceId) || $invoiceId === '') {
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->observer, \Billing\Application\Webhooks\WebhookProcessingObserver::class)->afterStep(step: 'invoice');
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->observer, \Billing\Application\Webhooks\WebhookProcessingObserver::class)->afterStep(step: 'ledger');

            return;
        }

        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->observer, \Billing\Application\Webhooks\WebhookProcessingObserver::class)->afterStep(step: 'invoice');
        $this->settleInvoice(invoiceId: $invoiceId);
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->observer, \Billing\Application\Webhooks\WebhookProcessingObserver::class)->afterStep(step: 'ledger');
    }

    private function settleInvoice(string $invoiceId): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.webhooks.processwebhookevent.settleInvoice');
        $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
        $status = $invoice->status;

        if ($status === InvoiceStatus::Paid) {
            return;
        }

        if (! in_array($status, [InvoiceStatus::Issued, InvoiceStatus::Overdue], true)) {
            throw new PermanentWebhookException("Invoice [{$invoiceId}] cannot be settled from [{$status->value}].");
        }

        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->markInvoicePaid, \Billing\Application\Invoices\MarkInvoicePaid::class)->execute(invoiceId: $invoiceId);
    }

    private function markProcessed(PaymentWebhook $webhook): void
    {
        $webhook->forceFill([
            'status' => WebhookStatus::Processed->value,
            'processed_at' => now(),
            'next_retry_at' => null,
            'last_error' => null,
        ])->save();
    }

    private function recordFailure(string $webhookId, Throwable $error): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.webhooks.processwebhookevent.recordFailure');
        DB::transaction(function () use ($webhookId, $error): void {
            $webhook = PaymentWebhook::query()->lockForUpdate()->find($webhookId);
            if ($webhook === null || $webhook->status === WebhookStatus::Processed) {
                return;
            }

            $attempts = $this->intAttribute(webhook: $webhook, attribute: 'attempt_count') + 1;
            $maxAttempts = max(1, $this->intConfig(key: 'billing.webhook.max_attempts', default: 5));
            $terminal = $this->isPermanent(error: $error) || $attempts >= $maxAttempts;

            $webhook->forceFill([
                'attempt_count' => $attempts,
                'last_error' => mb_substr($error->getMessage(), 0, 2000),
                'status' => ($terminal ? WebhookStatus::Failed : WebhookStatus::Retryable)->value,
                'next_retry_at' => $terminal ? null : now()->addSeconds($this->backoffSeconds(attempt: $attempts)),
                'processed_at' => $terminal ? now() : null,
            ])->save();
        });
    }

    private function isPermanent(Throwable $error): bool
    {
        if ($error instanceof PermanentWebhookException || $error instanceof LogicException) {
            return true;
        }

        if ($error instanceof RetryableWebhookException) {
            return false;
        }

        return $error instanceof QueryException && ! $this->isTransientQuery(error: $error);
    }

    private function isTransientQuery(QueryException $error): bool
    {
        $sqlState = $error->errorInfo[0] ?? $error->getCode();
        $state = is_string($sqlState) || is_int($sqlState) ? (string) $sqlState : '';

        return in_array($state, ['40001', '40P01', '55P03'], true);
    }

    private function backoffSeconds(int $attempt): int
    {
        $base = max(0, $this->intConfig(key: 'billing.webhook.backoff_base_seconds', default: 1));
        $cap = max(0, $this->intConfig(key: 'billing.webhook.backoff_cap_seconds', default: 300));
        if ($base === 0) {
            return 0;
        }

        $delay = $base * (2 ** max(0, $attempt - 1));

        return min($cap, $delay);
    }

    private function paymentId(Payment $payment): string
    {
        $paymentId = $payment->getKey();
        if (! is_string($paymentId)) {
            throw new PermanentWebhookException('Payment identifier must be a UUID string.');
        }

        return $paymentId;
    }

    private function intAttribute(PaymentWebhook $webhook, string $attribute): int
    {
        $value = $webhook->getAttribute($attribute);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    private function intConfig(string $key, int $default): int
    {
        $value = config($key, $default);
        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) ? (int) $value : $default;
    }
}
