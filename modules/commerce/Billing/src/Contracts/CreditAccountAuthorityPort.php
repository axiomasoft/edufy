<?php

declare(strict_types=1);

namespace Billing\Contracts;

/**
 * Stub port boundary for external Billium integration (I22 M5/M6/M7/M8).
 *
 * Production binds the fail-closed UnavailableCreditAccountAuthority adapter until the external
 * Billium package is connected. Internal Billing code does not implement duplicate billing rules.
 */
interface CreditAccountAuthorityPort
{
    public function authorizeHolderOperation(
        string $callerService,
        ?string $actorCredential,
        string $schoolId,
        ?string $accountRef,
        string $action,
        ?int $amountMinor = null,
        ?string $unit = null,
        ?string $purpose = null,
    ): CreditAccountAuthorityDecision;

    public function authorizeBoundedRecovery(
        string $callerService,
        string $operationId,
        string $reservationId,
        string $accountRef,
        string $action,
        ?int $amountMinor = null,
    ): CreditAccountAuthorityDecision;

    /**
     * @param  list<string>  $candidateAccountIds
     */
    public function resolveCanonicalAccount(
        string $schoolId,
        array $candidateAccountIds,
    ): CreditAccountAuthorityDecision;

    public function schoolBillingStatus(
        string $schoolId,
        string $fromUtc,
        string $toUtc,
    ): CreditAccountAuthorityDecision;
}
