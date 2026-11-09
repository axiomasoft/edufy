<?php

declare(strict_types=1);

namespace ContentStudio\Contracts\FilesBinding;

final readonly class ContentOriginalFilesBindingReceipt
{
    public function __construct(
        public string $operationId,
        public string $sourceId,
        public int $sourceRevision,
        public string $originalId,
        public int $rightsRevision,
        public string $fileVersionId,
        public int $versionNumber,
        public string $sha256,
        public int $sizeBytes,
        public string $contentType,
        public string $custodyReceiptRef,
        public string $bindingAuthority,
        public string $status,
        public bool $originalDisclosureAllowed,
        public bool $sectionReadAllowed,
        public string $commerceCaptureStatus = 'not_required',
        public ?string $witnessKind = null,
    ) {}
}
