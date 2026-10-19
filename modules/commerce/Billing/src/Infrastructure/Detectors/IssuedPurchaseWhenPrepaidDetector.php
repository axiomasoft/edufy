<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Domain\Models\Invoice;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final readonly class IssuedPurchaseWhenPrepaidDetector
{
    /** @return list<string> */
    public function invoiceIds(): array
    {
        $invoiceMorph = (new Invoice)->getMorphClass();

        OwnerAdmission::require('commerce.infrastructure.detectors.issuedpurchasewhenprepaiddetector.invoiceIds');

        return ModelSnapshot::stringList(DB::table('bil_invoices as invoice')
            ->join('bil_credit_entries as entry', function (JoinClause $join) use ($invoiceMorph): void {
                $join->on('entry.reference_id', '=', 'invoice.id')
                    ->where('entry.reference_type', '=', $invoiceMorph)
                    ->where('entry.entry_type', '=', 'purchase');
            })
            ->where('invoice.status', 'issued')
            ->whereNull('invoice.paid_at')
            ->orderBy('invoice.id')
            ->pluck('invoice.id')->all());
    }
}
