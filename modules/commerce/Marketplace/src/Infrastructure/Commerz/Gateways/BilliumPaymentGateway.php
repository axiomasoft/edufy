<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Gateways;

use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutPaymentStatus;
use Billing\Contracts\Payments\CheckoutRefundRequest;
use Billing\Contracts\Payments\CheckoutRefundStatus;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Sales\Gateways\Contracts\PaymentGateway;
use Commerz\Sales\Gateways\Data\GatewayPaymentRequest;
use Commerz\Sales\Gateways\Data\GatewayPaymentResult;
use Commerz\Sales\Gateways\Data\GatewayRefundRequest;
use Commerz\Sales\Gateways\Data\GatewayRefundResult;
use Commerz\Sales\Gateways\Enums\GatewayPaymentStatus;
use Commerz\Sales\Gateways\Enums\GatewayRefundStatus;
use Commerz\Sales\Gateways\Exceptions\PaymentDeclined;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Infrastructure\Commerz\Outbox\BilliumPaymentOutcomeToCommerzBridge;
use Marketplace\Infrastructure\Commerz\Refunds\AmbiguousRefundTargetException;
use Marketplace\Infrastructure\Commerz\Refunds\PaymentOrderTargetResolver;
use Marketplace\Infrastructure\Commerz\Refunds\RefundBlockedByConsumedUsageException;
use Marketplace\Infrastructure\Commerz\Refunds\RefundPreAuthorizationCoordinator;
use Marketplace\Infrastructure\Commerz\Refunds\RefundTargetNotFoundException;

readonly class BilliumPaymentGateway implements PaymentGateway
{
    public function __construct(
        protected BillingPaymentPort $payments,
        private PaymentOrderTargetResolver $targets,
        private RefundPreAuthorizationCoordinator $refunds,
        protected BilliumPaymentOutcomeToCommerzBridge $bridge,
    ) {}

    public function key(): string
    {
        return 'billium_acquiring';
    }

    protected function start(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        return $this->payments->initiateAcquiringPayment($request);
    }

    public function initiate(GatewayPaymentRequest $request): GatewayPaymentResult
    {
        $allocation = $this->bridge->prepare($request, $this->key() === 'billium_b2b_invoice');
        $key = $allocation->payment_group_ref;

        return $this->refunds->exclusively($key, function () use ($key, $request, $allocation) {
            $grouped = $allocation->order_group_id !== null;
            $owner = $grouped ? DB::table('cmz_order_groups')->where('id', $allocation->order_group_id)->sole()
                : DB::table('cmz_orders')->where('id', $allocation->order_id)->sole();
            $found = $grouped ? $this->payments->findPaymentByReference($key) : null;
            $outcome = $found ?? $this->start(new CheckoutPaymentRequest($key,
                $grouped ? $key : $request->orderRef, $grouped ? $owner->id : $request->orderNumber,
                $grouped ? (int) $owner->total_minor : $request->amount->amountMinor,
                $owner->currency, $owner->customer_ref, new DateTimeImmutable($owner->placed_at),
                $grouped ? null : $request->customerEmail, (int) $owner->tax_total_minor, $this->bridge->invoiceLines($allocation)));

            return $this->result($outcome, $key, $allocation);
        });
    }

    public function find(string $reference): ?GatewayPaymentResult
    {
        $allocation = $this->bridge->allocation($reference);
        $key = $allocation->payment_group_ref ?? $reference;

        return $this->refunds->exclusively($key, function () use ($key, $allocation) {
            $outcome = $this->findOutcome($key, $allocation);

            return $outcome === null ? null : $this->result($outcome, $key, $allocation);
        });
    }

    protected function findOutcome(string $key, ?object $allocation): ?CheckoutPaymentStatus
    {
        return $this->payments->findPaymentByReference($key);
    }

    private function result(CheckoutPaymentStatus $outcome, string $key, ?object $allocation): GatewayPaymentResult
    {
        $this->bridge->observed($key, $outcome);
        $currency = Currency::of($outcome->currency);
        $child = $allocation?->order_group_id !== null;
        $money = static fn (?int $value) => $value === null ? null
            : Money::ofMinor($child && $value > 0 ? (int) $allocation->allocated_minor : $value, $currency);

        return new GatewayPaymentResult(status: GatewayPaymentStatus::from($outcome->status),
            externalId: $child ? $outcome->billiumOperationRef.'/'.$allocation->order_id : $outcome->billiumOperationRef,
            authorized: $money($outcome->authorizedMinor), captured: $money($outcome->capturedMinor),
            actionUrl: $outcome->confirmationUrl, meta: ['payment_group_ref' => $key, 'billium_operation_ref' => $outcome->billiumOperationRef]);
    }

    public function refund(GatewayRefundRequest $request): GatewayRefundResult
    {
        return $this->refunds->exclusively($request->reference, function () use ($request): GatewayRefundResult {
            $binding = DB::transaction(function () use ($request) {
                $existing = $this->refunds->binding($request->reference)->lockForUpdate()->first();
                if ($existing !== null) {
                    return $existing;
                }
                try {
                    $target = $this->targets->resolveForRefund($request->reference, $request->paymentReference);

                    return $this->refunds->authorizeAndFreezeForGatewayRequest($request, $target);
                } catch (RefundBlockedByConsumedUsageException|RefundTargetNotFoundException|AmbiguousRefundTargetException $error) {
                    throw new PaymentDeclined($this->key(), $error->getMessage());
                }
            });
            if ($binding->payment_reference !== $request->paymentReference || $binding->state === 'failed_released'
                || (int) $binding->requested_minor !== $request->amount->amountMinor
                || $request->amount->amountMinor > $binding->max_refundable_minor) {
                throw new PaymentDeclined($this->key(), 'refund_binding_conflict');
            }
            if ($binding->state !== 'frozen_pending_submit') {
                return $this->lookupRefund($request->reference) ?? throw new PaymentDeclined($this->key(), 'provider_absent');
            }
            $payment = $this->bridge->allocation($request->paymentReference) ?? throw new LogicException('Missing payment allocation.');
            $outcome = $this->payments->initiateRefund(new CheckoutRefundRequest(
                $request->reference, $payment->payment_group_ref, $request->amount->amountMinor, $request->amount->currency->code,
                $binding->freeze_token, new DateTimeImmutable($binding->created_at), $request->reason));

            return $this->refundResult($request->reference, $outcome);
        });
    }

    public function findRefund(string $reference): ?GatewayRefundResult
    {
        return $this->refunds->exclusively($reference, fn () => $this->lookupRefund($reference));
    }

    private function lookupRefund(string $reference): ?GatewayRefundResult
    {
        $found = $this->payments->findRefundByReference($reference);
        if ($found === null) {
            $this->refunds->observed($reference, null);

            return null;
        }

        return $this->refundResult($reference, $found);
    }

    private function refundResult(string $reference, CheckoutRefundStatus $outcome): GatewayRefundResult
    {
        $status = GatewayRefundStatus::from($outcome->status);
        $this->refunds->observed($reference, $status->value);

        return new GatewayRefundResult(status: $status, externalId: $outcome->billiumRefundRef);
    }
}
