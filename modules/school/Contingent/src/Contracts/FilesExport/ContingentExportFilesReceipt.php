<?php

declare(strict_types=1);

namespace Contingent\Contracts\FilesExport;

final readonly class ContingentExportFilesReceipt
{
    public function __construct(
        public string $exportId,
        public string $schoolId,
        public string $ministryId,
        public string $operationId,
        public string $uploadId,
        public string $fileId,
        public string $fileVersionId,
        public int $versionNumber,
        public string $sha256,
        public int $sizeBytes,
        public string $frozenBasisHash,
        public string $requestHash,
        public string $leaseToken,
        public string $phase,
        public string $outcome,
        public bool $mayBind,
        public bool $mayDownload,
        public ?string $witnessKind = null,
    ) {}
}
