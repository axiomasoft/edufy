<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Infrastructure\Isolation\BillingPerimeterModelList;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class B2cBillingHolderExposureDetector
{
    /** @return list<string> */
    public function accountIds(): array
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.detectors.b2cbillingholderexposuredetector.accountIds');
        return ModelSnapshot::stringList(DB::table('bil_credit_accounts')
            ->whereIn('holder_type', BillingPerimeterModelList::b2cHolderTypes())
            ->whereExists(function (Builder $query): void {
                $query->select(DB::raw('1'))
                    ->from('bil_invoices as invoice')
                    ->whereColumn('invoice.customer_id', 'bil_credit_accounts.holder_id')
                    ->whereColumn('invoice.customer_type', 'bil_credit_accounts.holder_type')
                    ->where('invoice.status', 'overdue');
            })
            ->orderBy('id')->pluck('id')->all());
    }
}
