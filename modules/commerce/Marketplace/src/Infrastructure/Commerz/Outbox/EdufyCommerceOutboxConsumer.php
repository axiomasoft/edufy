<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Outbox;

use Billing\Contracts\CommerceFulfillmentPort;
use Billing\Contracts\Fulfillment\CreditPackFulfillmentRequest;
use Billing\Contracts\Fulfillment\PlanFulfillmentRequest;
use Billing\Contracts\Fulfillment\RefundFinalizeRequest;
use Billing\Contracts\Fulfillment\TutorSecondsFulfillmentRequest;
use Carbon\CarbonImmutable;
use Commerz\Identity\CustomerRef;
use Commerz\Identity\IdempotencyKey;
use Commerz\Outbox\Contracts\OutboxConsumer;
use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Payments\Data\InitiatePayment;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Marketplace\Domain\Market\Services\CommissionResolver;
use Marketplace\Infrastructure\Commerz\Fulfillment\PhysicalShipmentFulfillmentPort;
use Marketplace\Infrastructure\Commerz\Fulfillment\UnsupportedSellableFulfillmentTypeException;
use Marketplace\Infrastructure\Commerz\Refunds\RefundPreAuthorizationCoordinator;
use Marketplace\Infrastructure\Commerz\SchoolPortalChannelOwner;
use Marketplace\Infrastructure\Commerz\Sellables\EdufyMarketplaceSellableProvider;

final readonly class EdufyCommerceOutboxConsumer implements OutboxConsumer
{
    public function __construct(
        private CommerceFulfillmentPort $fulfillment,
        private PhysicalShipmentFulfillmentPort $shipments,
        private CommissionResolver $commission,
        private AuthorLedger $authors,
        private SubscriptionEventPublisher $events,
        private BilliumPaymentOutcomeToCommerzBridge $bridge,
        private RefundPreAuthorizationCoordinator $refunds,
    ) {}

    public function key(): string
    {
        return 'edufy.commerce';
    }

    public function consume(IntegrationEvent $event): void
    {
        $payload = $event->payload;
        if ($event->type === 'sales.payment_state_changed' && $payload['from'] !== 'paid' && $payload['to'] === 'paid') {
            DB::transaction(fn () => $this->paid($payload['order_id'], $event->occurredAt));
        } elseif ($event->type === 'sales.refund_succeeded') {
            $this->refunds->exclusively('refund:'.$payload['refund_id'], fn () => $this->refunded($payload, $event->occurredAt));
        } elseif ($event->type === 'edufy.checkout_payment_requested' || $event->type === 'b2b.quote_converted') {
            $invoice = $event->type === 'b2b.quote_converted';
            $orders = $invoice ? [substr($payload['order_ref'], 6)] : $payload['order_ids'];
            foreach ($orders as $id) {
                if ((int) DB::table('cmz_orders')->where('id', $id)->soleValue('amount_due_minor') > 0) {
                    app(Payments::class)->initiate(new InitiatePayment(new OrderId($id),
                        $invoice ? 'billium_b2b_invoice' : 'billium_acquiring', idempotencyKey: new IdempotencyKey('checkout:'.$id)));
                }
            }
        } else {
            $this->events->consume($event);
        }
    }

    private function paid(string $orderId, DateTimeImmutable $occurredAt): void
    {
        $order = DB::table('cmz_orders')->where('id', $orderId)->lockForUpdate()->sole();
        $timestamp = DB::table('cmz_order_events')->where(['order_id' => $orderId, 'type' => 'payment_state_changed'])
            ->where('data->to', 'paid')->orderBy('id')->value('created_at');
        $paidAt = $timestamp === null ? $occurredAt : new DateTimeImmutable($timestamp);
        foreach (DB::table('cmz_order_lines')->where('order_id', $orderId)->orderBy('position')->get() as $line) {
            $key = "cmz:order:{$orderId}:line:{$line->id}:fulfill";
            if (DB::table('mkt_order_line_fulfillments')->where('effect_key', $key)->exists()) {
                continue;
            }
            [$type, $id] = explode(':', $line->sellable_ref, 2);
            $dispatch = null;
            [$buyer, $student] = EdufyMarketplaceSellableProvider::participants(
                $order->customer_ref === null ? null : CustomerRef::fromString($order->customer_ref),
                json_decode($order->customer_groups, true, flags: JSON_THROW_ON_ERROR));
            $options = json_decode($line->options, true, flags: JSON_THROW_ON_ERROR);
            $pack = isset($options['edufy.pack']) ? json_decode($options['edufy.pack'], flags: JSON_THROW_ON_ERROR) : null;
            switch ($type) {
                case 'edufy.tariff_plan':
                    $school = $this->school($order);
                    $ministry = $school === null ? null : DB::table('cmz_b2b_business_units as s')
                        ->join('cmz_b2b_business_units as m', 'm.id', '=', 's.root_id')
                        ->where('s.code', 'school_'.$school)->value('m.code');
                    $ref = $this->fulfillment->fulfillTariffPlanLine(new PlanFulfillmentRequest($key, $id, $buyer, $paidAt,
                        $school, str_starts_with($ministry ?? '', 'ministry_') ? substr($ministry, 9) : null))->downstreamRef;
                    $this->events->changed($key, 'activated', $ref, 'order:'.$orderId, $order->customer_ref, $paidAt, $order->channel_id);
                    break;
                case 'edufy.ai_pack':
                    $pack ??= DB::table('mkt_ai_credit_packs')->where('id', $id)->sole();
                    $owner = match ($pack->target_segment) {
                        'school_topup' => 'school', 'parent_family' => 'parent', 'tutor' => 'tutor',
                        default => throw new LogicException('Unknown purchased credit pack segment.'),
                    };
                    $ownerId = $owner === 'school' ? ($this->school($order) ?? throw new LogicException('Missing purchasing school.')) : $buyer;
                    $ref = $this->fulfillment->fulfillAiCreditPackLine(new CreditPackFulfillmentRequest($key, $owner, $ownerId,
                        bcmul((string) $pack->credits_minor, (string) $line->quantity, 0), $pack->expires_after_days, $paidAt))->downstreamRef;
                    break;
                case 'edufy.tutor_pack':
                    $pack ??= DB::table('mkt_tutor_packs')->where('id', $id)->sole();
                    $ref = $this->fulfillment->fulfillTutorPackLine(new TutorSecondsFulfillmentRequest($key, $buyer,
                        bcmul((string) $pack->seconds_total, (string) intdiv($line->quantity, $pack->step_quantity), 0), $paidAt))->downstreamRef;
                    break;
                case 'edufy.listing':
                    $listing = MktListing::query()->findOrFail($id);
                    $amounts = $this->commission->amountsForListing($listing, bcdiv((string) $line->total_minor, '100', 2), CarbonImmutable::instance($paidAt));
                    $purchase = MktPurchase::query()->create($amounts + ['listing_id' => $id, 'buyer_id' => $buyer,
                        'student_id' => $student ?? $buyer, 'status' => 'paid', 'paid_at' => $paidAt, 'currency' => $order->currency]);
                    $this->authors->recordSaleIncome($purchase, $listing->author_profile_id);
                    $ref = $purchase->id;
                    break;
                default:
                    if ($type !== 'edufy.physical_merchandise' && ! ($type === 'variant' && ($line->kind === 'physical' || $line->requires_shipping))) {
                        throw new UnsupportedSellableFulfillmentTypeException($line->sellable_ref);
                    }
                    $dispatch = $this->shipments->enqueueShipment($key, $orderId, $line->id, $line->quantity)->shipmentDispatchId;
                    $ref = $dispatch;
            }
            DB::table('mkt_order_line_fulfillments')->insert(['order_id' => $orderId, 'order_line_id' => $line->id,
                'effect_key' => $key, 'sellable_ref' => $line->sellable_ref, 'downstream_ref' => $ref,
                'line_total_minor' => $line->total_minor, 'frozen_paid_at' => $paidAt->format('Y-m-d H:i:s.uP'),
                'shipment_dispatch_id' => $dispatch, 'status' => $dispatch === null ? 'fulfilled' : 'awaiting_shipment']);
        }
        $this->events->publish('commerce.order.paid', $orderId, [
            'order_id' => $orderId, 'order_number' => $order->number, 'customer_ref' => $order->customer_ref,
            'total_minor' => (int) $order->total_minor, 'currency' => $order->currency, 'paid_at' => $paidAt->format(DATE_ATOM),
        ], $paidAt, $order->channel_id);
    }

    private function school(object $order): ?string
    {
        $unit = DB::table('cmz_b2b_negotiated_quotes as q')
            ->join('cmz_b2b_business_units as s', 's.id', '=', 'q.business_unit_id')
            ->where('q.converted_order_ref', 'order:'.$order->id)->value('s.code');

        return str_starts_with($unit ?? '', 'school_') ? substr($unit, 7)
            : SchoolPortalChannelOwner::forChannel($order->channel_id);
    }

    private function refunded(array $payload, DateTimeImmutable $at): void
    {
        $query = DB::table('mkt_payment_refund_bindings')->where('refund_reference', 'refund:'.$payload['refund_id']);
        $binding = (clone $query)->first();
        if ($binding === null) {
            $gateway = DB::table('cmz_refunds')->where('id', $payload['refund_id'])->soleValue('gateway');
            if (in_array($gateway, ['billium_b2b_invoice', 'billium_acquiring'], true)) {
                throw new LogicException('Missing Billium refund binding.');
            }

            return;
        }
        if ($binding->state === 'settled') {
            return;
        }
        if ($binding->state === 'failed_released' || $binding->order_id !== $payload['order_id']
            || (int) $binding->requested_minor !== $payload['amount_minor']) {
            throw new LogicException('Refund evidence conflicts with its frozen binding.');
        }
        $allocation = $this->bridge->allocation($binding->payment_reference) ?? throw new LogicException('Missing payment allocation.');
        $this->fulfillment->finalizeFrozenRefund(new RefundFinalizeRequest($binding->refund_reference, $allocation->payment_group_ref,
            $binding->freeze_token, $payload['amount_minor'], $binding->max_refundable_minor, $binding->tax_minor, $payload['currency'], $at, $binding->order_line_id));
        DB::transaction(function () use ($binding, $allocation, $payload, $query): void {
            DB::table('mkt_payment_group_allocations')->where(['order_id' => $binding->order_id, 'payment_group_ref' => $allocation->payment_group_ref])
                ->increment('refunded_minor', $payload['amount_minor']);
            $query->update(['state' => 'settled', 'updated_at' => now()]);
        });
    }
}
