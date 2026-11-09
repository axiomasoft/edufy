<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Contingent\Contracts\FilesExport\ContingentExportFilesPort;
use Contingent\Contracts\FilesExport\ContingentExportFilesReceipt;
use DomainException;

final class SyntheticP11ContingentFilesWitnesses implements ContingentExportFilesPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_CONTINGENT_FILES_EXPORT_P11_WITNESS';

    /** @var array<string, ContingentExportFilesReceipt> */
    private array $byExportId = [];

    /** @var array<string, string> */
    private array $requesterByExportId = [];

    public function publishContingentExport(array $command): ContingentExportFilesReceipt
    {
        $exportId = (string) $command['export_id'];
        $schoolId = (string) $command['school_id'];
        $ministryId = (string) $command['ministry_id'];
        $operationId = (string) $command['operation_id'];
        $uploadId = (string) ($command['upload_id'] ?? '01950000-0000-7000-8000-000000000201');
        $fileId = (string) ($command['file_id'] ?? $uploadId);
        $fileVersionId = (string) ($command['file_version_id'] ?? $fileId);
        $versionNumber = (int) ($command['version_number'] ?? 1);
        $sha256 = strtolower((string) $command['sha256']);
        $sizeBytes = (int) ($command['size_bytes'] ?? 2048);
        $frozenBasisHash = strtolower((string) $command['frozen_basis_hash']);
        $leaseToken = (string) ($command['lease_token'] ?? 'lease-1');
        $requesterId = (string) ($command['requester_id'] ?? 'gov-requester-1');

        $requestHash = hash('sha256', json_encode([
            'export_id' => $exportId,
            'school_id' => $schoolId,
            'ministry_id' => $ministryId,
            'frozen_basis_hash' => $frozenBasisHash,
            'sha256' => $sha256,
            'size_bytes' => $sizeBytes,
        ], JSON_THROW_ON_ERROR));

        $phase = (string) ($command['simulated_phase'] ?? 'ready');
        $outcome = (string) ($command['simulated_outcome'] ?? ($phase === 'ready' ? 'applied' : 'unknown'));

        $receipt = new ContingentExportFilesReceipt(
            exportId: $exportId,
            schoolId: $schoolId,
            ministryId: $ministryId,
            operationId: $operationId,
            uploadId: $uploadId,
            fileId: $fileId,
            fileVersionId: $fileVersionId,
            versionNumber: $versionNumber,
            sha256: $sha256,
            sizeBytes: $sizeBytes,
            frozenBasisHash: $frozenBasisHash,
            requestHash: $requestHash,
            leaseToken: $leaseToken,
            phase: $phase,
            outcome: $outcome,
            mayBind: in_array($phase, ['attach', 'ready'], true) && $outcome !== 'rejected',
            mayDownload: $phase === 'ready' && $outcome === 'applied',
            witnessKind: self::WITNESS_KIND,
        );

        $this->byExportId[$exportId] = $receipt;
        $this->requesterByExportId[$exportId] = $requesterId;

        return $receipt;
    }

    public function recoverContingentExport(array $command): ContingentExportFilesReceipt
    {
        $exportId = (string) $command['export_id'];
        if (! isset($this->byExportId[$exportId])) {
            throw new DomainException("Unknown contingent export [{$exportId}].");
        }

        $prior = $this->byExportId[$exportId];

        if (isset($command['frozen_basis_hash']) && strtolower((string) $command['frozen_basis_hash']) !== $prior->frozenBasisHash) {
            throw new DomainException('New source rows or changed basis cannot silently mutate a frozen contingent export request.');
        }

        $incomingLease = (string) ($command['lease_token'] ?? $prior->leaseToken);
        if (($command['stale_worker'] ?? false) === true || ($incomingLease !== $prior->leaseToken && ($command['takeover_authorized'] ?? false) !== true)) {
            throw new DomainException('Lease/phase fence rejected stale worker write after takeover.');
        }

        if (($command['simulate_expired_bytes_404'] ?? false) === true) {
            $rejected = new ContingentExportFilesReceipt(
                exportId: $prior->exportId,
                schoolId: $prior->schoolId,
                ministryId: $prior->ministryId,
                operationId: $prior->operationId,
                uploadId: $prior->uploadId,
                fileId: $prior->fileId,
                fileVersionId: $prior->fileVersionId,
                versionNumber: $prior->versionNumber,
                sha256: $prior->sha256,
                sizeBytes: $prior->sizeBytes,
                frozenBasisHash: $prior->frozenBasisHash,
                requestHash: $prior->requestHash,
                leaseToken: $incomingLease,
                phase: 'bytes',
                outcome: 'rejected',
                mayBind: false,
                mayDownload: false,
                witnessKind: self::WITNESS_KIND,
            );
            $this->byExportId[$exportId] = $rejected;

            return $rejected;
        }

        if (($command['simulate_outage'] ?? false) === true) {
            $unknown = new ContingentExportFilesReceipt(
                exportId: $prior->exportId,
                schoolId: $prior->schoolId,
                ministryId: $prior->ministryId,
                operationId: $prior->operationId,
                uploadId: $prior->uploadId,
                fileId: $prior->fileId,
                fileVersionId: $prior->fileVersionId,
                versionNumber: $prior->versionNumber,
                sha256: $prior->sha256,
                sizeBytes: $prior->sizeBytes,
                frozenBasisHash: $prior->frozenBasisHash,
                requestHash: $prior->requestHash,
                leaseToken: $incomingLease,
                phase: $prior->phase,
                outcome: 'unknown',
                mayBind: false,
                mayDownload: false,
                witnessKind: self::WITNESS_KIND,
            );
            $this->byExportId[$exportId] = $unknown;

            return $unknown;
        }

        $recovered = new ContingentExportFilesReceipt(
            exportId: $prior->exportId,
            schoolId: $prior->schoolId,
            ministryId: $prior->ministryId,
            operationId: $prior->operationId,
            uploadId: $prior->uploadId,
            fileId: $prior->fileId,
            fileVersionId: $prior->fileVersionId,
            versionNumber: $prior->versionNumber,
            sha256: $prior->sha256,
            sizeBytes: $prior->sizeBytes,
            frozenBasisHash: $prior->frozenBasisHash,
            requestHash: $prior->requestHash,
            leaseToken: $incomingLease,
            phase: 'ready',
            outcome: 'applied',
            mayBind: true,
            mayDownload: true,
            witnessKind: self::WITNESS_KIND,
        );

        $this->byExportId[$exportId] = $recovered;

        return $recovered;
    }

    public function verifyExportVisibility(array $query): array
    {
        $exportId = (string) ($query['export_id'] ?? '');
        $action = (string) ($query['action'] ?? 'downloads.authorize');
        $fileHex = strtolower(str_replace('-', '', (string) ($query['file_id'] ?? '')));
        $sha256 = strtolower((string) ($query['sha256'] ?? ''));
        $purpose = "{$action}.file_{$fileHex}.sha256_{$sha256}";

        if (! isset($this->byExportId[$exportId])) {
            return [
                'allowed' => false,
                'purpose' => $purpose,
                'phase' => 'absent',
                'reason' => 'export_not_found',
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        $receipt = $this->byExportId[$exportId];
        $expectedHex = strtolower(str_replace('-', '', $receipt->fileId));

        if ($fileHex !== $expectedHex || $sha256 !== $receipt->sha256) {
            return [
                'allowed' => false,
                'purpose' => $purpose,
                'phase' => $receipt->phase,
                'reason' => 'exact_file_or_sha256_mismatch',
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if (($query['ministry_id'] ?? $receipt->ministryId) !== $receipt->ministryId || ($query['jurisdiction_active'] ?? true) !== true) {
            return [
                'allowed' => false,
                'purpose' => $purpose,
                'phase' => $receipt->phase,
                'reason' => 'ministry_jurisdiction_denied',
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if ($action === 'attach_file.attach') {
            $requesterMatches = ($query['requester_id'] ?? $this->requesterByExportId[$exportId]) === $this->requesterByExportId[$exportId];
            $allowed = $requesterMatches && in_array($receipt->phase, ['attach', 'ready'], true) && $receipt->outcome !== 'rejected';

            return [
                'allowed' => $allowed,
                'purpose' => $purpose,
                'phase' => $receipt->phase,
                'reason' => $allowed ? 'may_bind_verified' : 'bind_denied_phase_or_requester',
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        $allowed = $receipt->phase === 'ready' && $receipt->outcome === 'applied';

        return [
            'allowed' => $allowed,
            'purpose' => $purpose,
            'phase' => $receipt->phase,
            'reason' => $allowed ? 'may_download_verified' : 'pending_attachment_or_unready_export_denies_download',
            'witness_kind' => self::WITNESS_KIND,
        ];
    }
}
