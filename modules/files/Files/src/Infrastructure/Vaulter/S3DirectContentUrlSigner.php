<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use DateTimeImmutable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\Content\SignedContentUrl;
use Vaulter\Media\Contracts\Cas\DirectContentUrlSigner;

final readonly class S3DirectContentUrlSigner implements DirectContentUrlSigner
{
    private const string PUBLIC_DISK = 'school_public_cas';

    public function __construct(private VaulterDatabase $database, private EdufyVaulterTenantResolver $tenant) {}

    public function sign(ImmutableContentIdentity $content, DateTimeImmutable $expiresAt): SignedContentUrl
    {
        $now = new DateTimeImmutable;
        if ($expiresAt <= $now || $expiresAt > $now->modify('+300 seconds')) {
            throw new InvalidArgumentException('files.grants.ttl_exceeds_300s');
        }

        if ($content->disk !== self::PUBLIC_DISK || in_array($content->storageVersion, [null, '', 'null'], true)
            || config('filesystems.disks.'.self::PUBLIC_DISK.'.driver') !== 's3'
            || config('filesystems.disks.'.self::PUBLIC_DISK.'.versioned_public_non_pii') !== true) {
            throw new AccessDeniedHttpException;
        }

        $public = $this->database->transaction(function () use ($content): bool {
            return $this->database->connection()->table('v_blobs')
                ->join('v_file_revisions', 'v_file_revisions.blob_id', '=', 'v_blobs.id')
                ->join('v_files', 'v_files.current_revision_id', '=', 'v_file_revisions.id')
                ->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                ->join('v_drives', 'v_drives.id', '=', 'v_nodes.drive_id')
                ->where([
                    'v_blobs.id' => $content->blobId,
                    'v_blobs.tenant_id' => $this->tenant->current(),
                    'v_blobs.scope_key' => $content->scopeKey,
                    'v_blobs.disk' => $content->disk,
                    'v_blobs.storage_key' => $content->storageKey,
                    'v_blobs.storage_version' => $content->storageVersion,
                    'v_blobs.sha256' => $content->sha256,
                    'v_blobs.size_bytes' => $content->size,
                    'v_blobs.status' => 'committed',
                    'v_blobs.chunked' => false,
                    'v_file_revisions.status' => 'committed',
                    'v_file_revisions.scan_status' => 'clean',
                    'v_drives.profile' => 'school-materials',
                    'v_drives.status' => 'active',
                ])->whereNull([
                    'v_blobs.encryption_key_id', 'v_blobs.wrapped_dek', 'v_blobs.integrity_failed_at',
                    'v_blobs.quarantined_at', 'v_file_revisions.quarantined_at', 'v_nodes.trashed_at',
                ])->exists();
        });
        if (! $public) {
            throw new AccessDeniedHttpException;
        }

        // Pin the object version. A later overwrite must never change what this capability can read.
        $url = Storage::disk(self::PUBLIC_DISK)->temporaryUrl($content->storageKey, $expiresAt, [
            'VersionId' => $content->storageVersion,
            'ResponseContentDisposition' => 'attachment',
            'ResponseContentType' => 'application/octet-stream',
        ]);

        return new SignedContentUrl($url, $expiresAt, $content->fingerprint(), $content->storageVersion);
    }
}
