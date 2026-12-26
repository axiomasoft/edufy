<?php

declare(strict_types=1);

namespace Billing\Application\Grants;

use Billing\Contracts\CreditEntryType;
use Billing\Domain\Models\CreditEntry;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class ComputeGrantRemainder
{
    /** @return numeric-string */
    public function execute(string $accountId, string $periodKey): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.grants.computegrantremainder.execute', 'commerce');
        $grantEntry = CreditEntry::query()
            ->where('account_id', $accountId)
            ->where('entry_type', CreditEntryType::PlanGrant->value)
            ->where('period_key', $periodKey)
            ->first();

        if ($grantEntry === null) {
            return '0.0000';
        }

        $grantAmount = ModelSnapshot::numericFromScalar($grantEntry->delta);
        $consumed = DB::table('bil_credit_entries')
            ->where('account_id', $accountId)
            ->where('entry_type', CreditEntryType::Consume->value)
            ->where('created_at', '>=', $grantEntry->created_at)
            ->sum(DB::raw('ABS(delta::numeric)'));

        $consumedAmount = ModelSnapshot::numericFromScalar($consumed);
        /** @var numeric-string $remainder */
        $remainder = bcsub($grantAmount, $consumedAmount, 4);

        if (bccomp($remainder, '0', 4) < 0) {
            $remainder = '0.0000';
        }

        return $remainder;
    }
}
