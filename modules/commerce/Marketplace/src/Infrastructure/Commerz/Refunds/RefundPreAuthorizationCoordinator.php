<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Refunds;

use Billing\Contracts\Fulfillment\RefundPreAuthRequest;
use Billing\Contracts\RefundAuthorizationPort;
use Commerz\Sales\Gateways\Data\GatewayRefundRequest;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class RefundPreAuthorizationCoordinator
{
    public function __construct(private RefundAuthorizationPort $authorization) {}

    /** A session lock spans Tx A, the network call at Tx0, and Tx B. Process death releases it. */
    public function exclusively(string $reference, callable $operation): mixed
    {
        $db = DB::connection();
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('Provider operations require Tx0.');
        }
        $db->selectFromWriteConnection('SELECT pg_advisory_lock(hashtextextended(?, 73))', [$reference]);
        try {
            return $operation();
        } finally {
            $db->selectFromWriteConnection('SELECT pg_advisory_unlock(hashtextextended(?, 73))', [$reference]);
        }
    }

    public function binding(string $reference): Builder
    {
        return DB::table('mkt_payment_refund_bindings')->where('refund_reference', $reference);
    }

    public function authorizeAndFreezeForGatewayRequest(GatewayRefundRequest $request, RefundOrderTarget $target): object
    {
        $amount = $request->amount->amountMinor;
        $receipt = $this->authorization->preAuthorizeAndFreezeRefund(new RefundPreAuthRequest(
            $request->reference, $target->grantId, $target->lineTotalMinor, $amount, $target->taxMinor));
        if ($receipt->blockedReason !== null || $amount > $receipt->maxRefundableMinor || $receipt->freezeToken === null) {
            if ($receipt->freezeToken !== null) {
                $this->authorization->releaseFreeze($receipt->freezeToken, 'authorization_declined');
            }
            throw new RefundBlockedByConsumedUsageException($receipt->blockedReason ?? 'requested_amount_exceeds_unused_prorata');
        }
        $row = [
            'refund_reference' => $request->reference, 'payment_reference' => $request->paymentReference,
            'order_id' => $target->orderId, 'order_line_id' => $target->orderLineId, 'return_id' => $target->returnId,
            'seller_ref' => $target->sellerRef, 'freeze_token' => $receipt->freezeToken,
            'frozen_credits_minor' => $receipt->frozenCreditsMinor, 'requested_minor' => $amount,
            'max_refundable_minor' => $receipt->maxRefundableMinor, 'tax_minor' => $receipt->taxMinor,
            'state' => 'frozen_pending_submit',
        ];
        DB::table('mkt_payment_refund_bindings')->insert($row);

        return $this->binding($request->reference)->sole();
    }

    public function observed(string $reference, ?string $status): void
    {
        DB::transaction(function () use ($reference, $status): void {
            $query = $this->binding($reference);
            $row = (clone $query)->lockForUpdate()->first();
            if ($row === null || in_array($row->state, ['settled', 'failed_released'], true)) {
                return;
            }
            $state = 'submitted';
            if ($status === null || $status === 'failed') {
                $this->authorization->releaseFreeze($row->freeze_token, $status === null ? 'provider_absent' : 'provider_failed');
                $state = 'failed_released';
            }
            $query->update(['state' => $state, 'updated_at' => now()]);
        });
    }
}
