<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Domain\Models\Invoice;
use Billing\Infrastructure\Composition\OwnerAdmission;
use LogicException;

final readonly class InvoiceNumberGenerator
{
    public function assertAssigned(string $invoiceId): string
    {
        OwnerAdmission::require('commerce.infrastructure.payments.invoicenumbergenerator.assertAssigned');
        $number = Invoice::query()->whereKey($invoiceId)->value('number');
        if (! is_string($number) || $number === '') {
            throw new LogicException('Invoice number must be assigned by bil_invoices_number_trg.');
        }

        return $number;
    }
}
