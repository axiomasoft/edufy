<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable\Domain;

use ContentStudio\Application\Ports\Knowledge\MaterialRightsAuthorityPort;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;

/**
 * Default production adapter for external `azguard` material rights & lawful-processing authority.
 * Fails closed until live external policy/authority protocol wiring is attached.
 */
final class AzguardMaterialRightsAuthority implements MaterialRightsAuthorityPort
{
    public function authorizeRightsRevision(
        string $reviewerId,
        string $sourceId,
        int $sourceRevision,
        string $originalId,
        string $rightsBasis,
        string $evidenceRef,
        string $processingPolicyRef,
        string $processingPolicyRevision,
        array $allowedActions,
        array $allowedPurposes,
        array $allowedRegions,
        bool $requestIndefiniteTerm,
        bool $requestUnboundedAge,
    ): array {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('External azguard rights authority check must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.azguard.material_rights_authority',
            'azguard',
            'pending:content.azguard.material_rights_authority',
        );
    }

    public function authorizeRightsRevocation(
        string $actorId,
        string $sourceId,
        int $rightsRevision,
        string $reason,
    ): array {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('External azguard rights revocation authority check must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.azguard.material_rights_authority',
            'azguard',
            'pending:content.azguard.material_rights_authority',
        );
    }

    public function isProcessingPolicyRevisionAccepted(
        string $processingPolicyRef,
        string $processingPolicyRevision,
        string $action,
        string $purpose,
        string $region,
        ?string $providerResidency = null,
    ): bool {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('External azguard processing policy check must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.azguard.material_rights_authority',
            'azguard',
            'pending:content.azguard.material_rights_authority',
        );
    }
}
