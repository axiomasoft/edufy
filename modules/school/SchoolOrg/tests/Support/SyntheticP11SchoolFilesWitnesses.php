<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use DomainException;
use SchoolOrg\Contracts\FilesExport\SchoolReportFilesExportPort;
use SchoolOrg\Contracts\FilesExport\SchoolReportFilesReceipt;

final class SyntheticP11SchoolFilesWitnesses implements SchoolReportFilesExportPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_SCHOOL_FILES_EXPORT_P11_WITNESS';

    /** @var array<string, SchoolReportFilesReceipt> */
    private array $byOperationId = [];

    /** @var array<string, string> */
    private array $inputHashes = [];

    /** @var array<string, bool> */
    private array $reopenedDocuments = [];

    public function exportApprovedReportVersion(array $command): SchoolReportFilesReceipt
    {
        $operationId = (string) $command['operation_id'];
        $schoolId = (string) $command['school_id'];
        $documentId = (string) $command['document_id'];
        $approvedVersionId = (string) $command['approved_version_id'];
        $documentRevision = (int) ($command['document_revision'] ?? 1);
        $documentHash = (string) $command['document_hash'];
        $sourceHash = (string) $command['source_hash'];
        $audienceHash = (string) $command['audience_hash'];
        $bytesSha256 = (string) $command['bytes_sha256'];
        $sizeBytes = (int) ($command['size_bytes'] ?? 4096);
        $rendererVersion = (string) ($command['renderer_version'] ?? 'pdf-renderer-v1');

        $fingerprint = hash('sha256', json_encode([
            'school_id' => $schoolId,
            'document_id' => $documentId,
            'approved_version_id' => $approvedVersionId,
            'document_revision' => $documentRevision,
            'document_hash' => $documentHash,
            'source_hash' => $sourceHash,
            'audience_hash' => $audienceHash,
            'bytes_sha256' => $bytesSha256,
            'size_bytes' => $sizeBytes,
            'renderer_version' => $rendererVersion,
        ], JSON_THROW_ON_ERROR));

        if (isset($this->byOperationId[$operationId])) {
            if ($this->inputHashes[$operationId] !== $fingerprint) {
                throw new DomainException('Changing renderer, format, bytes, or audience requires a new operation_id and confirmation.');
            }

            return $this->byOperationId[$operationId];
        }

        $bindFailed = ($command['simulate_bind_failure'] ?? false) === true;
        $lostReply = ($command['simulate_lost_reply'] ?? false) === true;

        $status = $bindFailed ? 'rejected' : ($lostReply ? 'unknown' : 'applied');
        $disclosureAllowed = $status === 'applied' && ! isset($this->reopenedDocuments[$documentId]);

        $receipt = new SchoolReportFilesReceipt(
            operationId: $operationId,
            schoolId: $schoolId,
            documentId: $documentId,
            approvedVersionId: $approvedVersionId,
            documentRevision: $documentRevision,
            documentHash: $documentHash,
            sourceHash: $sourceHash,
            audienceHash: $audienceHash,
            bytesSha256: $bytesSha256,
            sizeBytes: $sizeBytes,
            rendererVersion: $rendererVersion,
            fileId: (string) ($command['file_id'] ?? '01950000-0000-7000-8000-000000000101'),
            fileVersionId: (string) ($command['file_version_id'] ?? '01950000-0000-7000-8000-000000000101'),
            fileVersionNumber: (int) ($command['file_version_number'] ?? 1),
            bindingId: $bindFailed ? 'unbound-private' : 'k2-bind-'.substr($fingerprint, 0, 12),
            status: $status,
            disclosureAllowed: $disclosureAllowed,
            disclosedAt: null,
            witnessKind: self::WITNESS_KIND,
        );

        $this->byOperationId[$operationId] = $receipt;
        $this->inputHashes[$operationId] = $fingerprint;

        return $receipt;
    }

    public function reconcileReportExport(array $query): SchoolReportFilesReceipt
    {
        $operationId = (string) $query['operation_id'];
        if (! isset($this->byOperationId[$operationId])) {
            return new SchoolReportFilesReceipt(
                operationId: $operationId,
                schoolId: (string) ($query['school_id'] ?? ''),
                documentId: (string) ($query['document_id'] ?? ''),
                approvedVersionId: (string) ($query['approved_version_id'] ?? ''),
                documentRevision: (int) ($query['document_revision'] ?? 1),
                documentHash: str_repeat('0', 64),
                sourceHash: str_repeat('0', 64),
                audienceHash: str_repeat('0', 64),
                bytesSha256: str_repeat('0', 64),
                sizeBytes: 0,
                rendererVersion: 'pdf-renderer-v1',
                fileId: '',
                fileVersionId: '',
                fileVersionNumber: 0,
                bindingId: '',
                status: 'absent',
                disclosureAllowed: false,
                disclosedAt: null,
                witnessKind: self::WITNESS_KIND,
            );
        }

        $prior = $this->byOperationId[$operationId];
        $reopened = isset($this->reopenedDocuments[$prior->documentId]) || ($query['document_reopened'] ?? false) === true;
        $resolvedStatus = $prior->status === 'unknown' && ($query['resolve_unknown_to_applied'] ?? true) === true
            ? 'applied'
            : $prior->status;

        $updated = new SchoolReportFilesReceipt(
            operationId: $prior->operationId,
            schoolId: $prior->schoolId,
            documentId: $prior->documentId,
            approvedVersionId: $prior->approvedVersionId,
            documentRevision: $prior->documentRevision,
            documentHash: $prior->documentHash,
            sourceHash: $prior->sourceHash,
            audienceHash: $prior->audienceHash,
            bytesSha256: $prior->bytesSha256,
            sizeBytes: $prior->sizeBytes,
            rendererVersion: $prior->rendererVersion,
            fileId: $prior->fileId,
            fileVersionId: $prior->fileVersionId,
            fileVersionNumber: $prior->fileVersionNumber,
            bindingId: $prior->bindingId,
            status: $resolvedStatus,
            disclosureAllowed: $resolvedStatus === 'applied' && ! $reopened,
            disclosedAt: ($query['issue_download'] ?? false) === true && $resolvedStatus === 'applied' && ! $reopened
                ? '2026-11-07T18:00:00Z'
                : null,
            witnessKind: self::WITNESS_KIND,
        );

        $this->byOperationId[$operationId] = $updated;

        return $updated;
    }

    public function markDocumentReopened(string $documentId): void
    {
        $this->reopenedDocuments[$documentId] = true;
    }
}
