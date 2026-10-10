<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Clients\Files;

use Closure;
use Contingent\Application\Ports\Files\AttachFile;
use Contingent\Application\Ports\Files\AttachmentKind;
use Contingent\Application\Ports\Files\FileData;
use Contingent\Application\Ports\Files\FileVisibility;
use Contingent\Application\Ports\Files\ScanStatus;
use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;

final readonly class HttpFilesAttachFile implements AttachFile
{
    public const string OPERATION = 'files.attach_file.attach';

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function attach(string $fileId, string $attachableType, string $attachableId): FileData
    {
        $result = $this->client->call(self::OPERATION, [
            'file_id' => $fileId,
            'attachable_type' => $attachableType,
            'attachable_id' => $attachableId,
        ], ($this->context)('attach_file.attach'));
        if (! $result->ok()) {
            throw new CapabilityUnavailable('school.files.attach_file.attach', 'files', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }

        return self::file($result, 'school.files.attach_file.attach');
    }

    public static function file(WireResult $result, string $capability): FileData
    {
        $row = is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($row)) {
            throw new CapabilityUnavailable($capability, 'files', 'wire:contract_violation:unknown');
        }
        $kind = AttachmentKind::tryFrom((string) ($row['kind'] ?? ''));
        $scan = ScanStatus::tryFrom((string) ($row['scan_status'] ?? ''));
        $visibility = FileVisibility::tryFrom((string) ($row['visibility'] ?? ''));
        if ($kind === null || $scan === null || $visibility === null) {
            throw new CapabilityUnavailable($capability, 'files', 'wire:contract_violation:unknown');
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
            expiresAt: self::date($row['expires_at'] ?? null),
            retentionHoldUntil: self::date($row['retention_hold_until'] ?? null),
            retentionHoldReason: is_string($row['retention_hold_reason'] ?? null) ? $row['retention_hold_reason'] : null,
        );
    }

    private static function date(mixed $value): ?DateTimeImmutable
    {
        return is_string($value) ? new DateTimeImmutable($value) : null;
    }
}
