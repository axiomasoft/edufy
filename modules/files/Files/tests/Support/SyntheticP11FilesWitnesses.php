<?php

declare(strict_types=1);

namespace Files\Tests\Support;

use DomainException;
use Files\Contracts\ExactVersion\ExactVersionBindingPort;
use Files\Contracts\ExactVersion\ExactVersionExportReceipt;

final class SyntheticP11FilesWitnesses implements ExactVersionBindingPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_FILES_VAULTER_P11_WITNESS';

    /** @var array<string, ExactVersionExportReceipt> */
    private array $byOperationId = [];

    /** @var array<string, ExactVersionExportReceipt> */
    private array $byFileVersionId = [];

    /** @var array<string, bool> */
    private array $revokedFileVersions = [];

    /** @var array<string, bool> */
    private array $heldFileVersions = [];

    public function bindExactVersion(array $command): ExactVersionExportReceipt
    {
        $operationId = (string) $command['operation_id'];
        $fileId = (string) $command['file_id'];
        $fileVersionId = (string) ($command['file_version_id'] ?? $fileId);
        $versionNumber = (int) $command['version_number'];
        $sha256 = strtolower((string) $command['sha256']);
        $sizeBytes = (int) $command['size_bytes'];
        $contentType = (string) $command['content_type'];
        $callerService = (string) $command['caller_service'];
        $ownerService = (string) $command['owner_service'];
        $objectType = (string) $command['object_type'];
        $objectId = (string) $command['object_id'];
        $expectedRevision = (int) $command['expected_object_revision'];
        $bindingMechanism = (string) $command['binding_mechanism'];

        $inputHash = hash('sha256', json_encode([
            'caller_service' => $callerService,
            'owner_service' => $ownerService,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'expected_object_revision' => $expectedRevision,
            'file_id' => $fileId,
            'file_version_id' => $fileVersionId,
            'version_number' => $versionNumber,
            'sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'content_type' => $contentType,
            'binding_mechanism' => $bindingMechanism,
        ], JSON_THROW_ON_ERROR));

        if (isset($this->byOperationId[$operationId])) {
            $prior = $this->byOperationId[$operationId];
            if ($prior->inputHash !== $inputHash) {
                throw new DomainException('Idempotent replay conflict: immutable input hash changed for operation_id.');
            }

            return $prior;
        }

        if (isset($this->byFileVersionId[$fileVersionId])) {
            $priorVersion = $this->byFileVersionId[$fileVersionId];
            if ($priorVersion->sha256 !== $sha256 || $priorVersion->sizeBytes !== $sizeBytes || $priorVersion->versionNumber !== $versionNumber) {
                throw new DomainException('Immutable file version violation: accepted bytes or version_number cannot be overwritten.');
            }
        }

        $status = (string) ($command['simulated_status'] ?? 'committed');
        $holdActive = (bool) ($command['hold_active'] ?? false);
        if ($holdActive) {
            $this->heldFileVersions[$fileVersionId] = true;
        }

        $disclosureAllowed = in_array($status, ['consumed', 'committed', 'ready'], true)
            && ! $holdActive
            && ! isset($this->revokedFileVersions[$fileVersionId]);

        $receipt = new ExactVersionExportReceipt(
            receiptId: 'rcpt-'.substr($inputHash, 0, 16),
            operationId: $operationId,
            callerService: $callerService,
            ownerService: $ownerService,
            objectType: $objectType,
            objectId: $objectId,
            expectedObjectRevision: $expectedRevision,
            fileId: $fileId,
            fileVersionId: $fileVersionId,
            versionNumber: $versionNumber,
            sha256: $sha256,
            sizeBytes: $sizeBytes,
            contentType: $contentType,
            bindingMechanism: $bindingMechanism,
            bindingId: 'bind-'.substr($inputHash, 16, 16),
            inputHash: $inputHash,
            status: $status,
            disclosureAllowed: $disclosureAllowed,
            holdActive: $holdActive,
            witnessKind: self::WITNESS_KIND,
        );

        $this->byOperationId[$operationId] = $receipt;
        $this->byFileVersionId[$fileVersionId] = $receipt;

        return $receipt;
    }

    public function reconcileReceipt(array $query): ExactVersionExportReceipt
    {
        $operationId = (string) $query['operation_id'];
        if (($query['simulate_busy_fence'] ?? false) === true) {
            return new ExactVersionExportReceipt(
                receiptId: 'rcpt-busy',
                operationId: $operationId,
                callerService: (string) $query['caller_service'],
                ownerService: (string) ($query['owner_service'] ?? $query['caller_service']),
                objectType: (string) $query['object_type'],
                objectId: (string) ($query['object_id'] ?? '00000000-0000-0000-0000-000000000000'),
                expectedObjectRevision: (int) ($query['expected_object_revision'] ?? 1),
                fileId: (string) ($query['file_id'] ?? '00000000-0000-0000-0000-000000000000'),
                fileVersionId: (string) ($query['file_version_id'] ?? '00000000-0000-0000-0000-000000000000'),
                versionNumber: 1,
                sha256: str_repeat('0', 64),
                sizeBytes: 1,
                contentType: 'application/pdf',
                bindingMechanism: 'k2_atomic',
                bindingId: 'bind-pending',
                inputHash: (string) ($query['expected_input_hash'] ?? str_repeat('0', 64)),
                status: 'in_progress',
                disclosureAllowed: false,
                holdActive: false,
                witnessKind: self::WITNESS_KIND,
            );
        }

        if (! isset($this->byOperationId[$operationId])) {
            return new ExactVersionExportReceipt(
                receiptId: 'rcpt-absent',
                operationId: $operationId,
                callerService: (string) $query['caller_service'],
                ownerService: (string) ($query['owner_service'] ?? $query['caller_service']),
                objectType: (string) $query['object_type'],
                objectId: (string) ($query['object_id'] ?? '00000000-0000-0000-0000-000000000000'),
                expectedObjectRevision: (int) ($query['expected_object_revision'] ?? 1),
                fileId: (string) ($query['file_id'] ?? '00000000-0000-0000-0000-000000000000'),
                fileVersionId: (string) ($query['file_version_id'] ?? '00000000-0000-0000-0000-000000000000'),
                versionNumber: 1,
                sha256: str_repeat('0', 64),
                sizeBytes: 1,
                contentType: 'application/pdf',
                bindingMechanism: 'k2_atomic',
                bindingId: 'bind-absent',
                inputHash: (string) ($query['expected_input_hash'] ?? str_repeat('0', 64)),
                status: 'absent',
                disclosureAllowed: false,
                holdActive: false,
                witnessKind: self::WITNESS_KIND,
            );
        }

        $saved = $this->byOperationId[$operationId];
        if (isset($query['expected_input_hash']) && $query['expected_input_hash'] !== $saved->inputHash) {
            throw new DomainException('Reconcile input_hash mismatch against committed operation receipt.');
        }

        $revoked = isset($this->revokedFileVersions[$saved->fileVersionId]);
        $held = isset($this->heldFileVersions[$saved->fileVersionId]);

        return new ExactVersionExportReceipt(
            receiptId: $saved->receiptId,
            operationId: $saved->operationId,
            callerService: $saved->callerService,
            ownerService: $saved->ownerService,
            objectType: $saved->objectType,
            objectId: $saved->objectId,
            expectedObjectRevision: $saved->expectedObjectRevision,
            fileId: $saved->fileId,
            fileVersionId: $saved->fileVersionId,
            versionNumber: $saved->versionNumber,
            sha256: $saved->sha256,
            sizeBytes: $saved->sizeBytes,
            contentType: $saved->contentType,
            bindingMechanism: $saved->bindingMechanism,
            bindingId: $saved->bindingId,
            inputHash: $saved->inputHash,
            status: $revoked ? 'revoked' : $saved->status,
            disclosureAllowed: ! $revoked && ! $held && $saved->disclosureAllowed,
            holdActive: $held,
            witnessKind: self::WITNESS_KIND,
        );
    }

    public function checkVisibilityAndDisclosure(array $query): array
    {
        $fileVersionId = (string) ($query['file_version_id'] ?? '');
        if (! isset($this->byFileVersionId[$fileVersionId])) {
            return [
                'allowed' => false,
                'reason' => 'version_not_found',
                'file_version_id' => $fileVersionId,
                'version_number' => 0,
                'sha256' => '',
                'hold_active' => false,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        $receipt = $this->byFileVersionId[$fileVersionId];
        $held = isset($this->heldFileVersions[$fileVersionId]) || ($query['hold_active'] ?? false) === true;
        $revoked = isset($this->revokedFileVersions[$fileVersionId]) || ($query['revoked'] ?? false) === true;

        if (($query['public_visibility_shortcut'] ?? false) === true && ($query['owner_allows'] ?? false) !== true) {
            return [
                'allowed' => false,
                'reason' => 'public_visibility_cannot_override_owner_denial',
                'file_version_id' => $receipt->fileVersionId,
                'version_number' => $receipt->versionNumber,
                'sha256' => $receipt->sha256,
                'hold_active' => $held,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if ($held) {
            return [
                'allowed' => false,
                'reason' => 'retention_hold_blocks_disclosure',
                'file_version_id' => $receipt->fileVersionId,
                'version_number' => $receipt->versionNumber,
                'sha256' => $receipt->sha256,
                'hold_active' => true,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if ($revoked) {
            return [
                'allowed' => false,
                'reason' => 'binding_or_rights_revoked',
                'file_version_id' => $receipt->fileVersionId,
                'version_number' => $receipt->versionNumber,
                'sha256' => $receipt->sha256,
                'hold_active' => false,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if (isset($query['expected_version_number']) && (int) $query['expected_version_number'] !== $receipt->versionNumber) {
            return [
                'allowed' => false,
                'reason' => 'stale_file_version_number',
                'file_version_id' => $receipt->fileVersionId,
                'version_number' => $receipt->versionNumber,
                'sha256' => $receipt->sha256,
                'hold_active' => false,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if (isset($query['expected_object_revision']) && (int) $query['expected_object_revision'] !== $receipt->expectedObjectRevision) {
            return [
                'allowed' => false,
                'reason' => 'stale_owner_object_revision',
                'file_version_id' => $receipt->fileVersionId,
                'version_number' => $receipt->versionNumber,
                'sha256' => $receipt->sha256,
                'hold_active' => false,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if (($query['action'] ?? 'download') === 'original_download' && ($query['bounded_section_only'] ?? false) === true) {
            return [
                'allowed' => false,
                'reason' => 'bounded_section_grant_cannot_disclose_full_original',
                'file_version_id' => $receipt->fileVersionId,
                'version_number' => $receipt->versionNumber,
                'sha256' => $receipt->sha256,
                'hold_active' => false,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        return [
            'allowed' => true,
            'reason' => 'authorized_exact_version',
            'file_version_id' => $receipt->fileVersionId,
            'version_number' => $receipt->versionNumber,
            'sha256' => $receipt->sha256,
            'hold_active' => false,
            'witness_kind' => self::WITNESS_KIND,
        ];
    }

    public function revokeVersion(string $fileVersionId): void
    {
        $this->revokedFileVersions[$fileVersionId] = true;
    }

    public function placeHold(string $fileVersionId): void
    {
        $this->heldFileVersions[$fileVersionId] = true;
    }
}
