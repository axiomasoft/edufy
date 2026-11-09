<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Billing\Contracts\CreditAccountAuthorityDecision;
use Billing\Contracts\CreditAccountAuthorityPort;

/**
 * SYNTHETIC test stub for future external Billium integration.
 *
 * Exercises the CreditAccountAuthorityPort contract in unit/feature tests without implementing
 * internal billing engine rules in production code.
 */
final class SyntheticCreditAccountAuthority implements CreditAccountAuthorityPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_BILLIUM_STUB';

    /** @var array<string, array{school_id: string, account_id: string, actions: list<string>, revoked?: bool, max_amount_minor?: int}> */
    private array $credentials = [];

    /** @var array<string, array{caller: string, operation_id: string, account_ref: string, max_amount_minor: int}> */
    private array $retainedObligations = [];

    /** @var array<string, string> */
    private array $canonicalAccounts = [];

    /**
     * @param  list<string>  $actions
     */
    public function grantCredential(
        string $credential,
        string $schoolId,
        string $accountId,
        array $actions = ['resolve', 'ledger.read', 'reserve'],
        bool $revoked = false,
        ?int $maxAmountMinor = null,
    ): void {
        $this->credentials[$credential] = [
            'school_id' => $schoolId,
            'account_id' => $accountId,
            'actions' => $actions,
            'revoked' => $revoked,
            'max_amount_minor' => $maxAmountMinor,
        ];
    }

    public function registerRetainedObligation(
        string $reservationId,
        string $callerService,
        string $operationId,
        string $accountRef,
        int $maxAmountMinor,
    ): void {
        $this->retainedObligations[$reservationId] = [
            'caller' => $callerService,
            'operation_id' => $operationId,
            'account_ref' => $accountRef,
            'max_amount_minor' => $maxAmountMinor,
        ];
    }

    public function designateCanonicalAccount(string $schoolId, string $accountId): void
    {
        $this->canonicalAccounts[$schoolId] = $accountId;
    }

    public function authorizeHolderOperation(
        string $callerService,
        ?string $actorCredential,
        string $schoolId,
        ?string $accountRef,
        string $action,
        ?int $amountMinor = null,
        ?string $unit = null,
        ?string $purpose = null,
    ): CreditAccountAuthorityDecision {
        if ($actorCredential === null || trim($actorCredential) === '') {
            return CreditAccountAuthorityDecision::deny('billium.null_credential_not_holder_authority');
        }
        $grant = $this->credentials[$actorCredential] ?? null;
        if ($grant === null) {
            return CreditAccountAuthorityDecision::deny('billium.unauthenticated_credential');
        }
        if (($grant['revoked'] ?? false) === true) {
            return CreditAccountAuthorityDecision::deny('billium.principal_revoked_or_expired');
        }
        if ($grant['school_id'] !== $schoolId) {
            return CreditAccountAuthorityDecision::deny('billium.school_scope_mismatch');
        }
        if ($accountRef !== null && $accountRef !== $grant['account_id'] && $accountRef !== 'school:'.$schoolId) {
            return CreditAccountAuthorityDecision::deny('billium.account_holder_mismatch');
        }
        if (! in_array($action, $grant['actions'], true)) {
            return CreditAccountAuthorityDecision::deny('billium.action_not_permitted');
        }
        if ($unit !== null && $unit !== 'XCR') {
            return CreditAccountAuthorityDecision::deny('billium.unit_mismatch');
        }
        if ($amountMinor !== null && $grant['max_amount_minor'] !== null && $amountMinor > $grant['max_amount_minor']) {
            return CreditAccountAuthorityDecision::deny('billium.amount_exceeds_holder_grant');
        }

        return CreditAccountAuthorityDecision::allow(
            reason: 'billium.synthetic_holder_authorized',
            canonicalAccountId: $grant['account_id'],
            billingStatus: 'reconciled',
            holderId: $schoolId,
            metadata: ['witness' => self::WITNESS_KIND, 'caller' => $callerService, 'purpose' => $purpose],
        );
    }

    public function authorizeBoundedRecovery(
        string $callerService,
        string $operationId,
        string $reservationId,
        string $accountRef,
        string $action,
        ?int $amountMinor = null,
    ): CreditAccountAuthorityDecision {
        if (! in_array($action, ['status', 'renew', 'capture', 'release'], true)) {
            return CreditAccountAuthorityDecision::deny('billium.recovery_action_forbidden');
        }
        $obligation = $this->retainedObligations[$reservationId] ?? null;
        if ($obligation === null) {
            return CreditAccountAuthorityDecision::deny('billium.retained_obligation_not_found');
        }
        if ($obligation['caller'] !== $callerService || $obligation['operation_id'] !== $operationId || $obligation['account_ref'] !== $accountRef) {
            return CreditAccountAuthorityDecision::deny('billium.retained_obligation_mismatch');
        }
        if ($amountMinor !== null && $amountMinor > $obligation['max_amount_minor']) {
            return CreditAccountAuthorityDecision::deny('billium.capture_exceeds_retained_obligation');
        }

        return CreditAccountAuthorityDecision::allow(
            reason: 'billium.synthetic_bounded_recovery_authorized',
            canonicalAccountId: $accountRef,
            billingStatus: 'reconciled',
            metadata: ['witness' => self::WITNESS_KIND, 'action' => $action],
        );
    }

    public function resolveCanonicalAccount(
        string $schoolId,
        array $candidateAccountIds,
    ): CreditAccountAuthorityDecision {
        if ($candidateAccountIds === []) {
            return CreditAccountAuthorityDecision::deny('commerce.account_not_found', billingStatus: 'missing');
        }
        if (count($candidateAccountIds) === 1) {
            return CreditAccountAuthorityDecision::allow(
                reason: 'billium.single_canonical_account',
                canonicalAccountId: $candidateAccountIds[0],
                billingStatus: 'reconciled',
                holderId: $schoolId,
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }
        $designated = $this->canonicalAccounts[$schoolId] ?? null;
        if ($designated !== null && in_array($designated, $candidateAccountIds, true)) {
            return CreditAccountAuthorityDecision::allow(
                reason: 'billium.designated_canonical_account',
                canonicalAccountId: $designated,
                billingStatus: 'reconciled',
                holderId: $schoolId,
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        return CreditAccountAuthorityDecision::deny('commerce.account_ambiguous', billingStatus: 'unreconciled');
    }

    public function schoolBillingStatus(
        string $schoolId,
        string $fromUtc,
        string $toUtc,
    ): CreditAccountAuthorityDecision {
        $canonical = $this->canonicalAccounts[$schoolId] ?? null;
        if ($canonical === null) {
            return CreditAccountAuthorityDecision::deny(
                reason: 'billium.external_billing_unreconciled',
                billingStatus: 'unknown',
                metadata: ['witness' => self::WITNESS_KIND, 'from_utc' => $fromUtc, 'to_utc' => $toUtc],
            );
        }

        return CreditAccountAuthorityDecision::allow(
            reason: 'billium.synthetic_billing_reconciled',
            canonicalAccountId: $canonical,
            billingStatus: 'reconciled',
            holderId: $schoolId,
            metadata: ['witness' => self::WITNESS_KIND, 'from_utc' => $fromUtc, 'to_utc' => $toUtc],
        );
    }
}
