<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Gateways;

use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutPaymentStatus;

final readonly class BilliumB2bInvoiceGateway extends BilliumPaymentGateway
{
    public function key(): string
    {
        return 'billium_b2b_invoice';
    }

    protected function findOutcome(string $key, ?object $allocation): ?CheckoutPaymentStatus
    {
        $found = parent::findOutcome($key, $allocation);
        if ($allocation === null || $found?->status === 'captured') {
            return $found;
        }
        // Finish a draft, act or render interrupted after the invoice was issued.
        $order = \Illuminate\Support\Facades\DB::table('cmz_orders')->where('id', $allocation->order_id)->sole();
        return $this->start(new CheckoutPaymentRequest($key, 'order:'.$order->id, $order->number,
            (int) $allocation->allocated_minor, $order->currency, $order->customer_ref,
            new \DateTimeImmutable($order->placed_at), taxMinor: (int) $allocation->tax_minor, lines: $this->bridge->invoiceLines($allocation)));
    }

    protected function start(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        $unit = \Illuminate\Support\Facades\DB::table('cmz_b2b_negotiated_quotes as q')
            ->join('cmz_b2b_business_units as u', 'u.id', '=', 'q.business_unit_id')
            ->where('q.converted_order_ref', $request->orderRef)->soleValue('u.code');
        if (!str_starts_with($unit, 'school_')) {
            throw new \DomainException('The approved quote requires a school billing profile.');
        }
        return $this->payments->issueB2bInvoice(new CheckoutPaymentRequest(...array_replace(get_object_vars($request),
            ['customerRef' => 'school:'.substr($unit, 7)])));
    }
}
