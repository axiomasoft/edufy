<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\Files;

use Closure;
use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Government\Application\Ports\Files\AttachmentKind;
use Government\Application\Ports\Files\FileData;
use Government\Application\Ports\Files\FileVisibility;
use Government\Application\Ports\Files\ResolveDownload;
use Government\Application\Ports\Files\ScanStatus;

final readonly class HttpFilesResolveDownload implements ResolveDownload
{
    public const string OPERATION = 'files.downloads.authorize';

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function resolve(string $fileId, string $actorId): ?FileData
    {
        $result = $this->client->call(self::OPERATION, [
            'file_id' => $fileId,
            'actor_id' => $actorId,
        ], ($this->context)('downloads.authorize'));
        if (! $result->ok()) {
            throw new CapabilityUnavailable('government.files.resolve_download.resolve', 'files', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
        $row = is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if ($row === null) {
            return null;
        }
        if (! is_array($row)) {
            throw new CapabilityUnavailable('government.files.resolve_download.resolve', 'files', 'wire:contract_violation:unknown');
        }
        $kind = AttachmentKind::tryFrom((string) ($row['kind'] ?? ''));
        $scan = ScanStatus::tryFrom((string) ($row['scan_status'] ?? ''));
        $visibility = FileVisibility::tryFrom((string) ($row['visibility'] ?? ''));
        if ($kind === null || $scan === null || $visibility === null) {
            throw new CapabilityUnavailable('government.files.resolve_download.resolve', 'files', 'wire:contract_violation:unknown');
        }

        return new FileData(
            id: (string) $row['id'],
            schoolId: is_string($row['school_id'] ?? null) ? $row['school_id'] : null,
            uploadedBy: (string) $row['uploaded_by'],
            disk: (string) $row['disk'],
            storageKey: (string) $row['storage_key'],
            originalName: (string) $row['original_name'],
            mime: (string) $row['mime'],
            sizeBytes: (int) $row['size_bytes'],
            kind: $kind,
            scanStatus: $scan,
            visibility: $visibility,
            attachableType: is_string($row['attachable_type'] ?? null) ? $row['attachable_type'] : null,
            attachableId: is_string($row['attachable_id'] ?? null) ? $row['attachable_id'] : null,
            expiresAt: is_string($row['expires_at'] ?? null) ? new DateTimeImmutable($row['expires_at']) : null,
            retentionHoldUntil: is_string($row['retention_hold_until'] ?? null) ? new DateTimeImmutable($row['retention_hold_until']) : null,
            retentionHoldReason: is_string($row['retention_hold_reason'] ?? null) ? $row['retention_hold_reason'] : null,
        );
    }
}
