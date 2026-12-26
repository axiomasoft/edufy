<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Refunds;

use Illuminate\Support\Facades\DB;

final class DatabasePaymentOrderTargetResolver implements PaymentOrderTargetResolver
{
    public function resolveForRefund(string $refundReference, string $paymentReference): RefundOrderTarget
    {
        $refund = DB::table('cmz_refunds as r')->join('cmz_payments as p', 'p.id', '=', 'r.payment_id')
            ->whereColumn('p.order_id', 'r.order_id')->where('r.reference', $refundReference)
            ->where('p.reference', $paymentReference)->first(['r.order_id', 'r.return_id']);
        if ($refund === null) {
            throw new RefundTargetNotFoundException('refund_payment_target_not_found');
        }
        $ids = $refund->return_id === null
            ? DB::table('cmz_order_lines')->where('order_id', $refund->order_id)->limit(2)->pluck('id')
            : DB::table('cmz_return_lines')->where('return_id', $refund->return_id)->distinct()->limit(2)->pluck('order_line_id');
        if ($ids->count() > 1) {
            throw new AmbiguousRefundTargetException('refund_target_ambiguous');
        }
        $line = DB::table('mkt_order_line_fulfillments as f')->join('cmz_order_lines as l', 'l.id', '=', 'f.order_line_id')
            ->whereColumn('l.order_id', 'f.order_id')->where('f.order_id', $refund->order_id)
            ->where('f.order_line_id', $ids->first())->lockForUpdate()
            ->first(['f.*', 'l.seller_ref', 'l.tax_lines']);
        if ($line === null || (! str_starts_with($line->sellable_ref, 'edufy.ai_pack:')
            && ! str_starts_with($line->sellable_ref, 'edufy.tutor_pack:'))) {
            throw new RefundTargetNotFoundException('refund_grant_target_not_found');
        }

        return new RefundOrderTarget($refund->order_id, $line->order_line_id, $line->seller_ref,
            $refund->return_id, $line->downstream_ref, (int) $line->line_total_minor,
            array_sum(array_column(json_decode($line->tax_lines, true, flags: JSON_THROW_ON_ERROR), 'amount_minor')));
    }
}
