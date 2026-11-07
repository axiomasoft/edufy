<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Knowledge;

/**
 * Port to external Files/Vault owner (`vaulter`) for verifying material original file-version
 * identity, immutable SHA-256 bytes, and custody receipt outside SQL transactions.
 */
interface MaterialOriginalCustodyPort
{
    /**
     * @return array{
     *   files_owner: string,
     *   file_version_id: string,
     *   version_number: int,
     *   sha256: string,
     *   size_bytes: int,
     *   content_type: string,
     *   custody_receipt_ref: string,
     *   scan_status?: string|null
     * }
     */
    public function verifyOriginalVersion(
        string $fileVersionId,
        int $versionNumber,
        string $sha256,
        int $sizeBytes,
        string $contentType,
        string $actorId,
    ): array;
}
