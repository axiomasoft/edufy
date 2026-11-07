<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Knowledge;

/**
 * Port to external authority & lawful-processing guard (`azguard`) for adjudicating
 * reviewer rights-revision authority and lawful processing policy outside SQL transactions.
 */
interface MaterialRightsAuthorityPort
{
    /**
     * @param  list<string>  $allowedActions
     * @param  list<string>  $allowedPurposes
     * @param  list<string>  $allowedRegions
     * @return array{
     *   authority_receipt_ref: string,
     *   processing_policy_ref: string,
     *   processing_policy_revision: string,
     *   indefinite_term_adjudicated: bool,
     *   unbounded_age_adjudicated: bool
     * }
     */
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
    ): array;

    /**
     * @return array{authority_receipt_ref: string}
     */
    public function authorizeRightsRevocation(
        string $actorId,
        string $sourceId,
        int $rightsRevision,
        string $reason,
    ): array;

    public function isProcessingPolicyRevisionAccepted(
        string $processingPolicyRef,
        string $processingPolicyRevision,
        string $action,
        string $purpose,
        string $region,
        ?string $providerResidency = null,
    ): bool;
}
