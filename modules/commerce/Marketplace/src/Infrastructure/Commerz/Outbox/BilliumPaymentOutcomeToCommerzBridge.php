<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Outbox;

use Billing\Contracts\Payments\CheckoutPaymentStatus;
use Commerz\Sales\Gateways\Data\GatewayPaymentRequest;
use Commerz\Sales\Gateways\Exceptions\InvalidGatewayResult;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Payments\Data\PaymentId;
use Commerz\Sales\Payments\Data\ReconcilePayment;
use Commerz\Sales\Payments\Exceptions\PaymentInProgress;
use Commerz\Sales\Payments\Exceptions\PaymentOutcomeUnknown;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Sales\Refunds\Data\ReconcileRefund;
use Commerz\Sales\Refunds\Data\RefundId;
use Commerz\Sales\Refunds\Exceptions\RefundInProgress;
use Commerz\Sales\Refunds\Exceptions\RefundOutcomeUnknown;
use Illuminate\Support\Facades\DB;
use LogicException;

final class BilliumPaymentOutcomeToCommerzBridge
{
    public function prepare(GatewayPaymentRequest $request, bool $invoice = false): object
    {
        if (DB::transactionLevel() !== 0 || ! str_starts_with($request->orderRef, 'order:')) {
            throw new LogicException('A persisted Sales order and Tx0 are required.');
        }

        return DB::transaction(function () use ($request, $invoice) {
            $order = DB::table('cmz_orders')->where('id', substr($request->orderRef, 6))->sole();
            $group = $order->order_group_id;
            $key = $group === null ? ($invoice ? 'b2b:' : '').$request->reference : 'order_group:'.$group;
            $rows = $group === null ? [(object) [
                'order_id' => $order->id, 'seller_ref' => DB::table('cmz_order_lines')->where('order_id', $order->id)->value('seller_ref'),
                'total_minor' => $request->amount->amountMinor, 'tax_minor' => $order->tax_total_minor,
            ]] : DB::table('cmz_order_group_allocations')->where('order_group_id', $group)->orderBy('order_id')->get()->all();
            $amount = $group === null ? $request->amount->amountMinor : DB::table('cmz_order_groups')->where('id', $group)->soleValue('total_minor');
            if (array_sum(array_column($rows, 'total_minor')) !== (int) $amount) {
                throw new LogicException('Group allocations do not match the order total.');
            }
            foreach ($rows as $row) {
                DB::table('mkt_payment_group_allocations')->insertOrIgnore([
                    'payment_group_ref' => $key, 'order_group_id' => $group, 'order_id' => $row->order_id,
                    'seller_ref' => $row->seller_ref ?? 'seller:edufy_platform', 'allocated_minor' => $row->total_minor,
                    'tax_minor' => $row->tax_minor, 'state' => 'created',
                ]);
            }
            $allocation = DB::table('mkt_payment_group_allocations')->where(['payment_group_ref' => $key, 'order_id' => $order->id])->sole();
            if ((int) $allocation->allocated_minor !== $request->amount->amountMinor || $order->currency !== $request->amount->currency->code) {
                throw new LogicException('Child payment must match its frozen allocation.');
            }

            return $allocation;
        });
    }

    /** Preserve each commercial line, even when several sellers share one provider payment. */
    public function invoiceLines(object $allocation): array
    {
        $orders = DB::table('cmz_orders')
            ->when($allocation->order_group_id !== null, fn ($q) => $q->where('order_group_id', $allocation->order_group_id),
                fn ($q) => $q->where('id', $allocation->order_id))->orderBy('id')->get();
        $items = [];
        foreach ($orders as $order) {
            $delivery = (int) $order->total_minor;
            $deliveryTax = (int) $order->tax_total_minor;
            foreach (DB::table('cmz_order_lines')->where('order_id', $order->id)->orderBy('position')->get() as $line) {
                $total = (int) $line->total_minor;
                $tax = array_sum(array_column(json_decode($line->tax_lines, true, flags: JSON_THROW_ON_ERROR), 'amount_minor'));
                $delivery -= $total;
                $deliveryTax -= $tax;
                if ($total === 0) {
                    continue;
                }
                $component = match (true) {
                    $line->requires_shipping || $line->kind === 'physical' => 'merch.'.$line->sellable_ref,
                    str_starts_with($line->sellable_ref, 'edufy.ai_pack:') => 'ai.credits',
                    default => $line->sellable_ref,
                };
                $items[] = ['id' => $line->id, 'name' => $line->name, 'component' => $component,
                    'quantity' => (int) $line->quantity, 'total' => $total, 'tax' => $tax];
            }
            if ($delivery < 0 || $deliveryTax < 0 || $deliveryTax > $delivery) {
                throw new LogicException('Order line amounts exceed the frozen Sales totals.');
            }
            if ($delivery > 0) {
                $items[] = ['id' => 'delivery:'.$order->id, 'name' => 'Доставка', 'component' => 'commerce.delivery',
                    'quantity' => 1, 'total' => $delivery, 'tax' => $deliveryTax];
            }
        }

        return $items;
    }

    public function allocation(string $paymentReference): ?object
    {
        $base = static fn () => DB::table('cmz_payments as p')->join('mkt_payment_group_allocations as a', 'a.order_id', '=', 'p.order_id')
            ->where('p.reference', $paymentReference);

        return $base()->whereNotNull('a.order_group_id')->first(['a.*'])
            ?? $base()->whereIn('a.payment_group_ref', [$paymentReference, 'b2b:'.$paymentReference])->first(['a.*']);
    }

    public function observed(string $key, CheckoutPaymentStatus $outcome): void
    {
        $rows = DB::table('mkt_payment_group_allocations')->where('payment_group_ref', $key);
        $sum = (int) (clone $rows)->sum('allocated_minor');
        foreach ([$outcome->capturedMinor, $outcome->authorizedMinor] as $amount) {
            if ($amount !== null && $amount !== 0 && $amount !== $sum) {
                throw new LogicException('Provider amount differs from the frozen allocation total.');
            }
        }
        $rows->update(['external_payment_ref' => $outcome->billiumOperationRef, 'state' => $outcome->status]);
    }

    public function reconcilePending(Payments $payments): void
    {
        $groups = DB::table('mkt_payment_group_allocations as a')->join('cmz_payments as p', 'p.order_id', '=', 'a.order_id')
            ->whereIn('p.status', ['unknown', 'pending', 'requires_action', 'initiating'])
            ->whereIn('p.gateway', ['billium_acquiring', 'billium_b2b_invoice'])
            ->groupBy('a.payment_group_ref')->orderByRaw('min(p.updated_at)')->limit(100)->pluck('a.payment_group_ref');
        foreach ($groups as $key) {
            $this->reconcile($key, $payments);
        }
    }

    public function reconcileRefunds(Refunds $refunds): void
    {
        $attempts = DB::table('cmz_refunds as r')
            ->join('mkt_payment_refund_bindings as b', 'b.refund_reference', '=', 'r.reference')
            ->whereIn('b.state', ['frozen_pending_submit', 'submitted'])
            ->whereIn('r.status', ['unknown', 'initiating', 'pending'])
            ->orderBy('r.updated_at')->limit(100)->pluck('r.id');
        foreach ($attempts as $id) {
            try {
                $refunds->reconcile(new ReconcileRefund(new RefundId($id)));
            } catch (RefundInProgress) {
                continue;
            } catch (RefundOutcomeUnknown|InvalidGatewayResult $error) {
                report($error);
            }
        }
    }

    public function reconcile(string $key, Payments $payments): void
    {
        $attempts = DB::table('mkt_payment_group_allocations as a')->join('cmz_payments as p', 'p.order_id', '=', 'a.order_id')
            ->where('a.payment_group_ref', $key)->whereIn('p.gateway', ['billium_acquiring', 'billium_b2b_invoice'])
            ->whereIn('p.status', ['unknown', 'pending', 'requires_action', 'initiating'])->orderBy('p.id')->pluck('p.id');
        foreach ($attempts as $id) {
            try {
                $payments->reconcile(new ReconcilePayment(new PaymentId($id)));
            } catch (PaymentInProgress) {
                continue;
            } catch (PaymentOutcomeUnknown $error) {
                report($error);
            }
        }
    }
}
