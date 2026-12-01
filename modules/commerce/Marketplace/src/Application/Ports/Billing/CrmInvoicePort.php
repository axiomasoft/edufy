<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Billing;

use Billing\Contracts\Payments\CheckoutPaymentRequest;

interface CrmInvoicePort
{
    /** Creates the local Commerz draft on the transaction that records its ID. */
    public function createDraft(string $schoolId, string $paidServiceRef): string;

    /** @return array{amountMinor: int, currency: string, taxMinor: int, lines: list<array{id: string, component: string, name: string, quantity: int, total: int, tax: int}>} */
    public function quoteDraft(string $draftId): array;

    /** Replays an invoice with the same payment reference after an unknown outcome. */
    public function issue(CheckoutPaymentRequest $request): string;
}
