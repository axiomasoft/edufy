<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Unavailable\Domain;

use Billing\Contracts\CreditAccountAuthorityDecision;
use Billing\Contracts\CreditAccountAuthorityPort;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Fail-closed default stub for external Billium integration.
 *
 * Refuses holder authority, canonical account disambiguation, and school billing reconciliation
 * until the external Billium adapter is wired.
 */
final class UnavailableCreditAccountAuthority implements CreditAccountAuthorityPort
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
    ): CreditAccountAuthorityDecision {
        throw new CapabilityUnavailable(
            'commerce.billing.credit_account_authority.authorizeHolderOperation',
            'commerce',
            'billium_integration_pending',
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
        throw new CapabilityUnavailable(
            'commerce.billing.credit_account_authority.authorizeBoundedRecovery',
            'commerce',
            'billium_integration_pending',
        );
    }

    public function resolveCanonicalAccount(
        string $schoolId,
        array $candidateAccountIds,
    ): CreditAccountAuthorityDecision {
        throw new CapabilityUnavailable(
            'commerce.billing.credit_account_authority.resolveCanonicalAccount',
            'commerce',
            'billium_integration_pending',
        );
    }

    public function schoolBillingStatus(
        string $schoolId,
        string $fromUtc,
        string $toUtc,
    ): CreditAccountAuthorityDecision {
        throw new CapabilityUnavailable(
            'commerce.billing.credit_account_authority.schoolBillingStatus',
            'commerce',
            'billium_integration_pending',
        );
    }
}
