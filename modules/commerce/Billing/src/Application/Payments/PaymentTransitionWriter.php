<?php

declare(strict_types=1);

namespace Billing\Application\Payments;

use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use LogicException;

final readonly class PaymentTransitionWriter
{
    public function __construct(private CreditLedger|false|null $ledger = null) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function transitionAction(string $edge, array $snapshot, array $payload): void
    {
        $paymentId = $this->stringField(snapshot: $snapshot, field: 'id');

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.payments.paymenttransitionwriter.transitionAction');
        match ($edge) {
            'payment.succeed' => Payment::query()->whereKey($paymentId)->update(['paid_at' => now()]),
            'payment.fail' => null,
            'payment.refund' => $this->onRefund(paymentId: $paymentId, snapshot: $snapshot),
            default => throw new LogicException("Unsupported payment edge [{$edge}]."),
        };
    }

    /** @param array<string, mixed> $snapshot */
    private function onRefund(string $paymentId, array $snapshot): void
    {
        $account = $this->resolveAccount(snapshot: $snapshot);
        $credits = $this->resolveCreditsForPayment(snapshot: $snapshot);

        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->ledger, \Billing\Contracts\CreditLedger::class)->refund(
            accountId: $account->id,
            amount: $credits,
            referenceType: (new Payment)->getMorphClass(),
            referenceId: $paymentId,
        );
    }

    /** @param array<string, mixed> $snapshot */
    private function resolveAccount(array $snapshot): CreditAccount
    {
        $customerType = $this->stringField(snapshot: $snapshot, field: 'customer_type');
        $customerId = $this->stringField(snapshot: $snapshot, field: 'customer_id');
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.payments.paymenttransitionwriter.resolveAccount');
        $account = CreditAccount::query()
            ->where('holder_type', $customerType)
            ->where('holder_id', $customerId)
            ->first();

        if ($account === null) {
            throw new LogicException('Credit account is required for payment ledger writes.');
        }

        return $account;
    }

    /** @param array<string, mixed> $snapshot */
    private function resolveCreditsForPayment(array $snapshot): string
    {
        $invoiceId = $snapshot['invoice_id'] ?? null;
        if (! is_string($invoiceId) || $invoiceId === '') {
            throw new LogicException('Payment refund requires a linked invoice.');
        }

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.payments.paymenttransitionwriter.resolveCreditsForPayment');
        $purchase = CreditEntry::query()
            ->where('reference_type', (new Invoice)->getMorphClass())
            ->where('reference_id', $invoiceId)
            ->orderByDesc('created_at')
            ->first();

        if ($purchase === null) {
            throw new LogicException('Purchase entry is required before payment refund.');
        }

        return ltrim((string) $purchase->delta, '+');
    }

    /** @param array<string, mixed> $snapshot */
    private function stringField(array $snapshot, string $field): string
    {
        $value = $snapshot[$field] ?? null;
        if (! is_string($value) || $value === '') {
            throw new LogicException("Payment snapshot field [{$field}] must be a non-empty string.");
        }

        return $value;
    }
}
