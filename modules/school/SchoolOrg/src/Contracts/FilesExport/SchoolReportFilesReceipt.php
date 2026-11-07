<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts\FilesExport;

final readonly class SchoolReportFilesReceipt
{
    public function __construct(
        public string $operationId,
        public string $schoolId,
        public string $documentId,
        public string $approvedVersionId,
        public int $documentRevision,
        public string $documentHash,
        public string $sourceHash,
        public string $audienceHash,
        public string $bytesSha256,
        public int $sizeBytes,
        public string $rendererVersion,
        public string $fileId,
        public string $fileVersionId,
        public int $fileVersionNumber,
        public string $bindingId,
        public string $status,
        public bool $disclosureAllowed,
        public ?string $disclosedAt = null,
        public ?string $witnessKind = null,
    ) {}
}
