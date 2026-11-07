<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Support;

use ContentStudio\Application\Ports\Knowledge\MaterialOriginalCustodyPort;
use ContentStudio\Application\Ports\Knowledge\MaterialRightsAuthorityPort;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * SYNTHETIC test witness for external `vaulter` material original file-version custody.
 * Never bound in production; used strictly to exercise ContentStudio original binding contracts.
 */
final class SyntheticVaulterMaterialOriginalCustody implements MaterialOriginalCustodyPort
{
    public const string WITNESS_KIND = 'SYNTHETIC';

    /** @var array<string, array{version_number:int,sha256:string,size_bytes:int,content_type:string,custody_receipt_ref:string,scan_status?:string|null}> */
    private array $versions = [];

    public int $calls = 0;

    public function registerVersion(
        string $fileVersionId,
        int $versionNumber,
        string $sha256,
        int $sizeBytes,
        string $contentType,
        ?string $custodyReceiptRef = null,
        ?string $scanStatus = null,
    ): void {
        $key = strtolower($fileVersionId).':'.$versionNumber;
        $this->versions[$key] = [
            'version_number' => $versionNumber,
            'sha256' => strtolower($sha256),
            'size_bytes' => $sizeBytes,
            'content_type' => $contentType,
            'custody_receipt_ref' => $custodyReceiptRef ?? "vaulter:synthetic-custody:{$fileVersionId}:v{$versionNumber}",
            'scan_status' => $scanStatus,
        ];
    }

    public function verifyOriginalVersion(
        string $fileVersionId,
        int $versionNumber,
        string $sha256,
        int $sizeBytes,
        string $contentType,
        string $actorId,
    ): array {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('SYNTHETIC vaulter witness refused call inside an active SQL transaction.');
        }

        $this->calls++;
        $key = strtolower($fileVersionId).':'.$versionNumber;
        if (! isset($this->versions[$key])) {
            throw new DomainException("SYNTHETIC vaulter witness has no committed version [{$key}].");
        }

        $record = $this->versions[$key];

        return [
            'files_owner' => 'vaulter',
            'file_version_id' => strtolower($fileVersionId),
            'version_number' => $record['version_number'],
            'sha256' => $record['sha256'],
            'size_bytes' => $record['size_bytes'],
            'content_type' => $record['content_type'],
            'custody_receipt_ref' => $record['custody_receipt_ref'],
            'scan_status' => $record['scan_status'],
        ];
    }
}

/**
 * SYNTHETIC test witness for external `azguard` material rights & lawful-processing authority.
 * Never bound in production; used strictly to exercise ContentStudio rights lifecycle contracts.
 */
final class SyntheticAzguardMaterialRightsAuthority implements MaterialRightsAuthorityPort
{
    public const string WITNESS_KIND = 'SYNTHETIC';

    /** @var array<string, bool> */
    private array $authorizedReviewers = [];

    /** @var array<string, bool> */
    private array $acceptedPolicies = [];

    public bool $allowIndefiniteTerm = true;

    public bool $allowUnboundedAge = true;

    public int $authorizeCalls = 0;

    public int $revokeCalls = 0;

    public int $policyCalls = 0;

    public function allowReviewer(string $reviewerId): void
    {
        $this->authorizedReviewers[strtolower($reviewerId)] = true;
    }

    public function revokeReviewer(string $reviewerId): void
    {
        unset($this->authorizedReviewers[strtolower($reviewerId)]);
    }

    public function acceptPolicy(string $policyRef, string $policyRevision): void
    {
        $this->acceptedPolicies[$policyRef.'@'.$policyRevision] = true;
    }

    public function rejectPolicy(string $policyRef, string $policyRevision): void
    {
        $this->acceptedPolicies[$policyRef.'@'.$policyRevision] = false;
    }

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
        if (DB::transactionLevel() > 0) {
            throw new DomainException('SYNTHETIC azguard witness refused call inside an active SQL transaction.');
        }

        $this->authorizeCalls++;
        $normalizedReviewer = strtolower($reviewerId);
        if (! ($this->authorizedReviewers[$normalizedReviewer] ?? false)) {
            throw new DomainException("SYNTHETIC azguard witness denied reviewer [{$reviewerId}].");
        }

        $policyKey = $processingPolicyRef.'@'.$processingPolicyRevision;
        if (($this->acceptedPolicies[$policyKey] ?? true) === false) {
            throw new DomainException("SYNTHETIC azguard witness rejected policy [{$policyKey}].");
        }

        return [
            'authority_receipt_ref' => "azguard:synthetic-rights:{$sourceId}:s{$sourceRevision}:{$normalizedReviewer}",
            'processing_policy_ref' => $processingPolicyRef,
            'processing_policy_revision' => $processingPolicyRevision,
            'indefinite_term_adjudicated' => $requestIndefiniteTerm && $this->allowIndefiniteTerm,
            'unbounded_age_adjudicated' => $requestUnboundedAge && $this->allowUnboundedAge,
        ];
    }

    public function authorizeRightsRevocation(
        string $actorId,
        string $sourceId,
        int $rightsRevision,
        string $reason,
    ): array {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('SYNTHETIC azguard witness refused revocation call inside an active SQL transaction.');
        }

        $this->revokeCalls++;
        $normalizedActor = strtolower($actorId);
        if (! ($this->authorizedReviewers[$normalizedActor] ?? false)) {
            throw new DomainException("SYNTHETIC azguard witness denied revocation actor [{$actorId}].");
        }

        return [
            'authority_receipt_ref' => "azguard:synthetic-revoke:{$sourceId}:r{$rightsRevision}:{$normalizedActor}",
        ];
    }

    public function isProcessingPolicyRevisionAccepted(
        string $processingPolicyRef,
        string $processingPolicyRevision,
        string $action,
        string $purpose,
        string $region,
        ?string $providerResidency = null,
    ): bool {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('SYNTHETIC azguard witness refused policy check inside an active SQL transaction.');
        }

        $this->policyCalls++;
        $policyKey = $processingPolicyRef.'@'.$processingPolicyRevision;

        return $this->acceptedPolicies[$policyKey] ?? true;
    }
}
