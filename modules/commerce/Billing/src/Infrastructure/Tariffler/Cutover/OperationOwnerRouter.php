<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Cutover;

use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\CreditAccount;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tariffler\Core\Data\Ref;

final class OperationOwnerRouter
{
    public function account(string $ref, bool $lock = false): object
    {
        $query = DB::connection('commerce')->table('bil_credit_accounts');
        if (Str::isUuid($ref)) {
            $query->where('id', $ref);
        } else {
            [$type, $id] = array_pad(explode(':', $ref, 2), 2, '');
            if (! Str::isUuid($id)) {
                throw new DomainException('invalid_account_ref');
            }
            $query->whereIn('holder_type', match ($type) {
                'school' => ['school', ...CreditAccount::SCHOOL_HOLDER_TYPES],
                'family', 'parent' => ['parent', 'family', LegacyMorphTypes::USER],
                'tutor' => ['tutor', LegacyMorphTypes::USER],
                'ministry' => ['ministry'],
                default => throw new DomainException('unknown_account_holder'),
            })->where('holder_id', $id);
        }
        $account = ($lock ? $query->lockForUpdate() : $query)->sole();
        if (isset($type) && $this->holder($account)->type !== ($type === 'family' ? 'parent' : $type)) {
            throw new DomainException('account_holder_mismatch');
        }

        return $account;
    }

    public function holder(object $account): Ref
    {
        $type = match ($account->holder_type) {
            'org_schools', LegacyMorphTypes::SCHOOL, 'school' => 'school',
            'family', 'parent' => 'parent',
            'tutor', 'ministry' => $account->holder_type,
            LegacyMorphTypes::USER => DB::connection('commerce')->table('bil_tariffler_pool_refs')
                ->where(['space_id' => config('tariffler.space_id'), 'owner_id' => $account->holder_id])
                ->whereIn('owner_type', ['parent', 'tutor'])->distinct()->soleValue('owner_type'),
            default => throw new DomainException('unknown_account_holder'),
        };

        return new Ref('edufy', $type, $account->holder_id);
    }

    public function forReserve(string $ref): string
    {
        $writer = CutoverJournal::entry($this->account($ref)->id)?->writer_owner ?? config('tariffler.cutover.default_mode');

        return $writer === 'shadow' ? 'legacy' : $writer;
    }

    public function forReservation(string $reservationId, string $caller): string
    {
        return DB::connection('commerce')->table('bil_reservation_routing')
            ->where(['reservation_id' => $reservationId, 'caller_service' => $caller])->soleValue('financial_owner');
    }
}
