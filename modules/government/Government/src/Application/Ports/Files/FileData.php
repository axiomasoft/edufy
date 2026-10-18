<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

use DateTimeImmutable;

/** Local consumer copy of Files/Contracts/FileData (owner: files); calls stay within the files owner boundary. */
final readonly class FileData
{
    public function __construct(
        public string $id,
        public ?string $schoolId,
        public string $uploadedBy,
        public string $disk,
        public string $storageKey,
        public string $originalName,
        public string $mime,
        public int $sizeBytes,
        public AttachmentKind $kind,
        public FileVisibility $visibility,
        public ?string $attachableType,
        public ?string $attachableId,
        public ?DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $retentionHoldUntil,
        public ?string $retentionHoldReason,
    ) {}

    public function boundTo(string $attachableType, string $attachableId): self
    {
        return new self(
            id: $this->id,
            schoolId: $this->schoolId,
            uploadedBy: $this->uploadedBy,
            disk: $this->disk,
            storageKey: $this->storageKey,
            originalName: $this->originalName,
            mime: $this->mime,
            sizeBytes: $this->sizeBytes,
            kind: $this->kind,
            visibility: $this->visibility,
            attachableType: $attachableType,
            attachableId: $attachableId,
            expiresAt: $this->expiresAt,
            retentionHoldUntil: $this->retentionHoldUntil,
            retentionHoldReason: $this->retentionHoldReason,
        );
    }
}
