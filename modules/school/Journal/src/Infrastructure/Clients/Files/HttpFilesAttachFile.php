<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Clients\Files;

use Closure;
use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Journal\Application\Ports\Files\AttachFile;
use Journal\Application\Ports\Files\AttachmentKind;
use Journal\Application\Ports\Files\FileData;
use Journal\Application\Ports\Files\FileVisibility;
use Journal\Application\Ports\Files\ScanStatus;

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

        return self::file($result, 'school.files.attach_file.attach');
    }

    public static function file(WireResult $result, string $capability): FileData
    {
        if (! $result->ok()) {
            throw new CapabilityUnavailable($capability, 'files', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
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
            expiresAt: self::date($row['expires_at'] ?? null, $capability),
            retentionHoldUntil: self::date($row['retention_hold_until'] ?? null, $capability),
            retentionHoldReason: is_string($row['retention_hold_reason'] ?? null) ? $row['retention_hold_reason'] : null,
        );
    }

    private static function date(mixed $value, string $capability): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw new CapabilityUnavailable($capability, 'files', 'wire:contract_violation:unknown');
        }

        return new DateTimeImmutable($value);
    }
}
