<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Billing\Application\Reservations\ReservationRejected;
use Billing\Application\Reservations\SettleReservation;
use Billing\Contracts\PackageUsageSettlementDecision;
use Billing\Contracts\PackageUsageSettlementPort;
use Billing\Domain\Models\CreditAccount;
use Illuminate\Support\Str;
use Tariffler\Core\Storage\CatalogStore;

final readonly class TarifflerBilliumUsageSettlement implements PackageUsageSettlementPort
{
    public function __construct(
        private CatalogStore $catalog,
        private EdufyAuthorityVerifier $authority,
        private SettleReservation $legacy,
    ) {}

    public function admitPackageInvocation(
        string $callerService,
        string $operationId,
        string $requestHash,
        string $accountRef,
        int $amountMinor,
        string $purpose,
        int $leaseSeconds,
    ): PackageUsageSettlementDecision {
        if ($callerService !== 'ai' || ! Str::isUuid($operationId) || ! preg_match('/\A[0-9a-f]{64}\z/', $requestHash)
            || $amountMinor < 1 || $leaseSeconds < 1 || $leaseSeconds > 3600 || $purpose === '') {
            return $this->deny($operationId, 'commerce.package_usage_invalid_admission');
        }

        $accounts = CreditAccount::query();
        if (str_starts_with($accountRef, 'school:') && Str::isUuid(substr($accountRef, 7))) {
            $accounts->whereIn('holder_type', CreditAccount::SCHOOL_HOLDER_TYPES)->where('holder_id', substr($accountRef, 7));
        } elseif (Str::isUuid($accountRef)) {
            $accounts->whereKey($accountRef);
        } else {
            return $this->deny($operationId, 'commerce.account_not_found');
        }
        $matches = $accounts->limit(2)->get();
        if ($matches->count() !== 1) {
            return $this->deny($operationId, 'commerce.account_unavailable');
        }
        $account = $matches->sole();
        $writer = $this->catalog->connection()->table('trf_cutover_journal')->where([
            'space_id' => config('tariffler.space_id'), 'account_id' => $account->id,
        ])->value('writer_owner') ?? config('tariffler.cutover.default_mode');
        if ($writer !== 'legacy') {
            return $this->deny($operationId, 'commerce.package_usage_requires_prepared_reservation');
        }
        if (in_array($account->holder_type, CreditAccount::SCHOOL_HOLDER_TYPES, true)) {
            try {
                $profile = $this->authority->schoolProfile($account->holder_id);
                if ($profile['billing_mode'] === 'ministry_delegated') {
                    return $this->deny($operationId, 'commerce.school_has_no_own_credit_route');
                }
                if ($profile['billing_mode'] === 'delegated_plus_topup') {
                    $this->authority->verifyMinistryDelegation($account->holder_id, $profile['ministry_id']);
                }
            } catch (\RuntimeException) {
                return $this->deny($operationId, 'commerce.authority_unavailable');
            }
        }

        // The legacy application service owns the actual hold and debits until the account is cut over.
        return new PackageUsageSettlementDecision(true, 'admitted', $operationId, accountId: $account->id,
            metadata: ['financial_owner' => 'legacy']);
    }

    public function settleKnownInvocation(
        string $callerService,
        string $reservationId,
        string $usageEventId,
        int $usageVersion,
        string $certainty,
        string $stage,
        int $requestCount,
        int $amountMinor,
        ?string $supersedesEventId = null,
    ): PackageUsageSettlementDecision {
        if (! Str::isUuid($usageEventId) || $usageVersion !== 1 || $supersedesEventId !== null
            || $certainty !== 'actual' || $stage !== 'complete' || $requestCount !== 1 || $amountMinor < 1) {
            return $this->deny('capture:'.$reservationId, 'commerce.package_usage_not_confirmable_for_capture', $reservationId);
        }

        return $this->inspect($callerService, $reservationId, 'capture', ['reserved', 'expired', 'captured']);
    }

    public function releaseProvenNotSentInvocation(
        string $callerService,
        string $reservationId,
        string $stage,
        int $requestCount,
        bool $possibleCost,
        string $provenNotSentReason,
    ): PackageUsageSettlementDecision {
        if ($stage !== 'refused' || $requestCount !== 0 || $possibleCost || trim($provenNotSentReason) === '') {
            return $this->deny('release:'.$reservationId, 'commerce.cannot_release_possible_or_unknown_provider_cost', $reservationId);
        }

        return $this->inspect($callerService, $reservationId, 'release', ['reserved', 'expired', 'released']);
    }

    public function inspectUnknownInvocation(
        string $callerService,
        string $reservationId,
        string $invocationId,
        string $reason,
    ): PackageUsageSettlementDecision {
        if ($invocationId === '' || $reason === '') {
            return $this->deny('status:'.$reservationId, 'commerce.package_usage_invalid_observation', $reservationId);
        }

        return $this->inspect($callerService, $reservationId, 'status', ['reserved', 'expired']);
    }

    private function inspect(string $caller, string $reservation, string $action, array $states): PackageUsageSettlementDecision
    {
        $operation = $action.':'.$reservation;
        if ($caller !== 'ai' || ! Str::isUuid($reservation)) {
            return $this->deny($operation, 'commerce.reservation_not_found', $reservation);
        }
        try {
            $row = $this->legacy->status($caller, $reservation);
        } catch (ReservationRejected $error) {
            return $this->deny($operation, $error->reason, $reservation);
        }
        if (! in_array($row->state, $states, true)) {
            return $this->deny($operation, 'commerce.reservation_already_'.$row->state, $reservation);
        }

        return new PackageUsageSettlementDecision(true, $row->state, $operation, $reservation, $row->account_ref,
            metadata: ['financial_owner' => 'legacy']);
    }

    private function deny(string $operation, string $reason, ?string $reservation = null): PackageUsageSettlementDecision
    {
        return new PackageUsageSettlementDecision(false, 'denied', $operation, $reservation, reason: $reason);
    }
}
