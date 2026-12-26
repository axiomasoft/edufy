<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Cutover;

use Billing\Contracts\CreditAccountAuthorityDecision as Decision;
use Billing\Contracts\CreditAccountAuthorityPort;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billium\Contracts\Exceptions\ProblemException;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

final readonly class EdufyCreditAccountAuthority implements CreditAccountAuthorityPort
{
    public function __construct(private EdufyMerchantCredentials $authority) {}

    public function authorizeHolderOperation(
        string $callerService, ?string $actorCredential, string $schoolId, ?string $accountRef, string $action,
        ?int $amountMinor = null, ?string $unit = null, ?string $purpose = null,
    ): Decision {
        if (trim($actorCredential ?? '') === '' || ! in_array($action, ['resolve', 'ledger.read', 'reserve'], true)
            || ($unit !== null && $unit !== 'XCR') || ($action === 'reserve' && ($amountMinor < 1 || $unit !== 'XCR'))) {
            return Decision::deny('billium.invalid_holder_request');
        }
        try {
            $grant = $this->authority->claims('credit-holder', [config('billium.installation_ref'), config('edufy-billing-host.environment'),
                $callerService, hash('sha256', $actorCredential), $schoolId, $action, $purpose]);
        } catch (ProblemException) {
            return Decision::deny('billium.unauthenticated_credential');
        }
        $id = $grant['accountId'] ?? null;
        if (($grant['active'] ?? false) !== true || ! is_string($id)
            || ($accountRef !== null && $accountRef !== 'school:'.$schoolId && $accountRef !== $id)
            || ($amountMinor !== null && (! is_int($grant['maxAmountMinor'] ?? null) || $amountMinor > $grant['maxAmountMinor'] || $amountMinor < 0))) {
            return Decision::deny('billium.holder_grant_mismatch');
        }

        return $this->resolveCanonicalAccount($schoolId, [$id]);
    }

    public function authorizeBoundedRecovery(string $callerService, string $operationId, string $reservationId,
        string $accountRef, string $action, ?int $amountMinor = null): Decision
    {
        if (! in_array($action, ['status', 'renew', 'capture', 'release'], true)) {
            return Decision::deny('billium.recovery_action_forbidden');
        }
        $row = DB::connection(config('billium.connection'))->table('commerce.bil_reservations')
            ->where(['id' => $reservationId, 'caller' => $callerService, 'operation_id' => $operationId, 'account_ref' => $accountRef])->first();
        if ($row === null || ($amountMinor !== null && ($amountMinor < 0 || $amountMinor > (int) $row->amount_minor))
            || ($action !== 'status' && ! in_array($row->state, ['reserved', 'expired'], true))) {
            return Decision::deny('billium.retained_obligation_mismatch');
        }

        return Decision::allow('billium.bounded_recovery', $accountRef);
    }

    public function resolveCanonicalAccount(string $schoolId, array $candidateAccountIds): Decision
    {
        $matches = DB::connection(config('billium.connection'))->table('commerce.bil_credit_accounts')
            ->whereIn('holder_type', CreditAccount::SCHOOL_HOLDER_TYPES)->where('holder_id', $schoolId)->pluck('id');
        if ($matches->isEmpty()) {
            return Decision::deny('commerce.account_not_found', 'missing');
        }
        $id = $matches->first();
        if ($matches->count() > 1) {
            try {
                $grant = $this->authority->claims('canonical-account', [config('billium.installation_ref'),
                    config('edufy-billing-host.environment'), $schoolId]);
                $id = $grant['accountId'] ?? null;
            } catch (ProblemException) {
                return Decision::deny('commerce.account_ambiguous', 'unreconciled');
            }
        }

        return is_string($id) && $matches->containsStrict($id) && in_array($id, $candidateAccountIds, true)
            ? Decision::allow('billium.canonical_account', $id, holderId: $schoolId)
            : Decision::deny('commerce.account_holder_mismatch');
    }

    public function schoolBillingStatus(string $schoolId, string $fromUtc, string $toUtc): Decision
    {
        if (new DateTimeImmutable($fromUtc) >= new DateTimeImmutable($toUtc)) {
            return Decision::deny('billium.invalid_billing_period');
        }
        try {
            $period = $this->authority->claims('reconciled-period', [config('billium.installation_ref'),
                config('edufy-billing-host.environment'), $schoolId, $fromUtc, $toUtc]);
        } catch (ProblemException) {
            return Decision::deny('billium.external_billing_unreconciled');
        }

        return $this->resolveCanonicalAccount($schoolId, [$period['accountId'] ?? null]);
    }
}
