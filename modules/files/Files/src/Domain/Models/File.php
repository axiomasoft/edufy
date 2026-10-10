<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Files\Contracts\AttachmentKind;
use Files\Contracts\FileData;
use Files\Contracts\FileVisibility;
use Files\Contracts\ScanStatus;
use Files\Database\Factories\FileFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string|null $school_id
 * @property string|null $uploaded_by
 * @property string|null $attachable_type
 * @property string|null $attachable_id
 * @property string $disk
 * @property string $storage_key
 * @property string $original_name
 * @property string $mime
 * @property int $size_bytes
 * @property string|null $sha256
 * @property int $version_number
 * @property int $scan_revision
 * @property string|null $owner_service
 * @property string|null $owner_purpose
 * @property int|null $expected_object_revision
 * @property AttachmentKind $kind
 * @property ScanStatus $scan_status
 * @property FileVisibility $visibility
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $bytes_purged_at
 * @property CarbonImmutable|null $retention_hold_until
 * @property string|null $retention_hold_reason
 */
#[PersonalData(subject: 'uploaded_by')]
#[Table(name: 'att_files')]
final class File extends Model
{
    /** @use HasFactory<FileFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = ['expires_at', 'bytes_purged_at', 'retention_hold_until', 'retention_hold_reason', 'scan_status', 'visibility'];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'bytes_purged_at' => 'immutable_datetime',
            'retention_hold_until' => 'immutable_datetime',
            'kind' => AttachmentKind::class,
            'scan_status' => ScanStatus::class,
            'visibility' => FileVisibility::class,
            'size_bytes' => 'integer',
            'version_number' => 'integer',
            'scan_revision' => 'integer',
            'expected_object_revision' => 'integer',
        ];
    }

    protected static function newFactory(): FileFactory
    {
        return FileFactory::new();
    }

    public function toData(): FileData
    {
        $kind = $this->enumValue($this->kind, AttachmentKind::class);
        $scanStatus = $this->enumValue($this->scan_status, ScanStatus::class);
        $visibility = $this->enumValue($this->visibility, FileVisibility::class);
        if (($kind === null || $scanStatus === null || $visibility === null) && $this->exists) {
            $this->refresh();
            $kind = $this->enumValue($this->kind, AttachmentKind::class);
            $scanStatus = $this->enumValue($this->scan_status, ScanStatus::class);
            $visibility = $this->enumValue($this->visibility, FileVisibility::class);
        }
        if ($kind === null || $scanStatus === null || $visibility === null) {
            throw new LogicException('Файл без публичных статусов сканирования и видимости.');
        }

        return new FileData(
            id: $this->id,
            schoolId: $this->school_id,
            uploadedBy: (string) ($this->uploaded_by ?? ''),
            disk: (string) $this->disk,
            storageKey: (string) $this->storage_key,
            originalName: (string) $this->original_name,
            mime: (string) $this->mime,
            sizeBytes: (int) $this->size_bytes,
            kind: $kind,
            scanStatus: $scanStatus,
            visibility: $visibility,
            attachableType: $this->attachable_type,
            attachableId: $this->attachable_id,
            expiresAt: $this->expires_at,
            retentionHoldUntil: $this->retention_hold_until,
            retentionHoldReason: $this->retention_hold_reason,
        );
    }

    /**
     * @template T of \BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T|null
     */
    private function enumValue(mixed $value, string $enum): mixed
    {
        if ($value instanceof $enum) {
            return $value;
        }

        return is_string($value) && $value !== '' ? $enum::tryFrom($value) : null;
    }
}
