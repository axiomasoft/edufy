<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

/**
 * C2.2: hands bytes Government generated (an export) to Files and binds them to a Government object. Files stores and
 * scans the bytes; every download asks Government again (government.visibility.check), so the binding grants nothing.
 */
interface StoreGeneratedFile
{
    public function create(string $schoolId, string $purpose, string $contentType, string $sha256, int $sizeBytes, string $operationId): string;

    /**
     * The immutable upload resource is the byte intake's idempotency key.
     *
     * @throws UploadUnavailable when Files definitively refuses a missing/expired upload without applying bytes
     */
    public function write(string $fileId, string $bytes): void;

    /** @return array{file_version_id: string, scan_status: string, sha256: string} */
    public function scan(string $schoolId, string $fileId, string $operationId): array;

    public function attach(string $schoolId, string $fileId, string $attachableType, string $attachableId, string $actorCredential, string $operationId): void;
}
