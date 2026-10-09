<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Infrastructure\Payments\InvoiceNumberGenerator;
use LogicException;

final readonly class InvoiceTransitionWriter
{
    public function __construct(
        private CreditLedger|false|null $ledger = null,
        private InvoiceNumberGenerator|false|null $numbers = null,
    ) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function transitionAction(string $edge, array $snapshot, array $payload): void
    {
        $invoiceId = $this->stringField(snapshot: $snapshot, field: 'id');

        match ($edge) {
            'invoice.issue' => $this->onIssue(invoiceId: $invoiceId, snapshot: $snapshot, payload: $payload),
            'invoice.pay', 'invoice.pay_overdue' => $this->onPaid(invoiceId: $invoiceId, snapshot: $snapshot, payload: $payload),
            'invoice.cancel' => $this->onCancel(invoiceId: $invoiceId, snapshot: $snapshot, payload: $payload),
            'invoice.overdue' => $this->onOverdue(invoiceId: $invoiceId),
            default => throw new LogicException("Unsupported invoice edge [{$edge}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function onIssue(string $invoiceId, array $snapshot, array $payload): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.invoices.invoicetransitionwriter.onIssue');
        Invoice::query()->whereKey($invoiceId)->update(['issued_at' => now()]);
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->numbers, \Billing\Infrastructure\Payments\InvoiceNumberGenerator::class)->assertAssigned(invoiceId: $invoiceId);

        if ($this->isPostpaid(payload: $payload)) {
            $this->recordPurchase(invoiceId: $invoiceId, snapshot: $snapshot);
        }
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function onPaid(string $invoiceId, array $snapshot, array $payload): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.invoices.invoicetransitionwriter.onPaid');
        Invoice::query()->whereKey($invoiceId)->update(['paid_at' => now()]);

        if (! $this->isPostpaid(payload: $payload)) {
            $this->recordPurchase(invoiceId: $invoiceId, snapshot: $snapshot);
        }
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function onCancel(string $invoiceId, array $snapshot, array $payload): void
    {
        $status = $this->statusValue(snapshot: $snapshot);
        if ($status !== 'issued' || ! $this->isPostpaid(payload: $payload)) {
            return;
        }

        $account = $this->resolveAccount(snapshot: $snapshot);
        $credits = $this->extractCredits(snapshot: $snapshot);
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.invoices.invoicetransitionwriter.onCancel');
        $purchase = CreditEntry::query()
            ->where('account_id', $account->id)
            ->where('reference_type', (new Invoice)->getMorphClass())
            ->where('reference_id', $invoiceId)
            ->first();

        if ($purchase === null) {
            return;
        }

        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->ledger, \Billing\Contracts\CreditLedger::class)->adjustment(
            accountId: $account->id,
            delta: $this->negate(amount: $credits),
            comment: 'Compensating adjustment for cancelled postpaid invoice '.$invoiceId,
            referenceType: (new Invoice)->getMorphClass(),
            referenceId: $invoiceId,
        );
    }

    private function onOverdue(string $invoiceId): void
    {
        // Status transition is handled by StateMachinePort; no ledger side-effect.
    }

    /** @param array<string, mixed> $snapshot */
    private function recordPurchase(string $invoiceId, array $snapshot): void
    {
        $account = $this->resolveAccount(snapshot: $snapshot);
        $credits = $this->extractCredits(snapshot: $snapshot);

        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->ledger, \Billing\Contracts\CreditLedger::class)->purchase(
            accountId: $account->id,
            amount: $credits,
            referenceType: (new Invoice)->getMorphClass(),
            referenceId: $invoiceId,
        );
    }

    /** @param array<string, mixed> $payload */
    private function isPostpaid(array $payload): bool
    {
        return ($payload['postpaid_invoicing'] ?? false) === true;
    }

    /** @param array<string, mixed> $snapshot */
    private function resolveAccount(array $snapshot): CreditAccount
    {
        $customerType = $this->stringField(snapshot: $snapshot, field: 'customer_type');
        $customerId = $this->stringField(snapshot: $snapshot, field: 'customer_id');
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.invoices.invoicetransitionwriter.resolveAccount');
        $account = CreditAccount::query()
            ->where('holder_type', $customerType)
            ->where('holder_id', $customerId)
            ->first();

        if ($account === null) {
            throw new LogicException('Credit account is required for invoice ledger writes.');
        }

        return $account;
    }

    /** @param array<string, mixed> $snapshot */
    private function extractCredits(array $snapshot): string
    {
        $items = $snapshot['items'] ?? null;
        if (! is_array($items)) {
            throw new LogicException('Invoice items must contain credits.');
        }

        $total = '0.0000';
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $credits = $item['credits'] ?? null;
            if (is_numeric($credits)) {
                $total = bcadd($total, number_format((float) $credits, 4, '.', ''), 4);
            }
        }

        if (bccomp($total, '0', 4) <= 0) {
            throw new LogicException('Invoice credits total must be positive.');
        }

        return $total;
    }

    /** @param array<string, mixed> $snapshot */
    private function statusValue(array $snapshot): string
    {
        $status = $snapshot['status'] ?? null;

        if ($status instanceof \BackedEnum) {
            return (string) $status->value;
        }

        return is_string($status) ? $status : '';
    }

    /** @param array<string, mixed> $snapshot */
    private function stringField(array $snapshot, string $field): string
    {
        $value = $snapshot[$field] ?? null;
        if (! is_string($value) || $value === '') {
            throw new LogicException("Invoice snapshot field [{$field}] must be a non-empty string.");
        }

        return $value;
    }

    private function negate(string $amount): string
    {
        $normalized = number_format((float) $amount, 4, '.', '');

        return bccomp($normalized, '0', 4) <= 0 ? $normalized : bcmul($normalized, '-1', 4);
    }
}
