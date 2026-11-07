<?php

declare(strict_types=1);

namespace Files\Contracts\ExactVersion;

final readonly class ExactVersionExportReceipt
{
    public function __construct(
        public string $receiptId,
        public string $operationId,
        public string $callerService,
        public string $ownerService,
        public string $objectType,
        public string $objectId,
        public int $expectedObjectRevision,
        public string $fileId,
        public string $fileVersionId,
        public int $versionNumber,
        public string $sha256,
        public int $sizeBytes,
        public string $contentType,
        public string $bindingMechanism,
        public string $bindingId,
        public string $inputHash,
        public string $status,
        public bool $disclosureAllowed,
        public bool $holdActive = false,
        public ?string $witnessKind = null,
    ) {}

    public function isCommitted(): bool
    {
        return in_array($this->status, ['consumed', 'committed', 'ready'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'receipt_id' => $this->receiptId,
            'operation_id' => $this->operationId,
            'caller_service' => $this->callerService,
            'owner_service' => $this->ownerService,
            'object_type' => $this->objectType,
            'object_id' => $this->objectId,
            'expected_object_revision' => $this->expectedObjectRevision,
            'file_id' => $this->fileId,
            'file_version_id' => $this->fileVersionId,
            'version_number' => $this->versionNumber,
            'sha256' => $this->sha256,
            'size_bytes' => $this->sizeBytes,
            'content_type' => $this->contentType,
            'binding_mechanism' => $this->bindingMechanism,
            'binding_id' => $this->bindingId,
            'input_hash' => $this->inputHash,
            'status' => $this->status,
            'disclosure_allowed' => $this->disclosureAllowed,
            'hold_active' => $this->holdActive,
            'witness_kind' => $this->witnessKind,
        ];
    }
}
