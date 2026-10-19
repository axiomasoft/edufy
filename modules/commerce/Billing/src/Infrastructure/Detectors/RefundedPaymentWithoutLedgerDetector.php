<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Domain\Models\Payment;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class RefundedPaymentWithoutLedgerDetector
{
    /** @return list<string> */
    public function paymentIds(): array
    {
        $paymentMorph = (new Payment)->getMorphClass();

        OwnerAdmission::require('commerce.infrastructure.detectors.refundedpaymentwithoutledgerdetector.paymentIds');

        return ModelSnapshot::stringList(DB::table('bil_payments as payment')
            ->where('payment.status', 'refunded')
            ->whereNotExists(function (Builder $query) use ($paymentMorph): void {
                $query->select(DB::raw('1'))
                    ->from('bil_credit_entries as entry')
                    ->where('entry.entry_type', 'refund')
                    ->where('entry.reference_type', $paymentMorph)
                    ->whereColumn('entry.reference_id', 'payment.id');
            })
            ->orderBy('payment.id')
            ->pluck('payment.id')->all());
    }
}
