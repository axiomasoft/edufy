<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Carbon\CarbonImmutable;
use Files\Database\Factories\FileFactory;
use Files\Domain\Enums\AttachmentKind;
use Files\Domain\Enums\FileVisibility;
use Files\Domain\Enums\ScanStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $disk
 * @property string $storage_key
 * @property CarbonImmutable $created_at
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
        ];
    }

    protected static function newFactory(): FileFactory
    {
        return FileFactory::new();
    }
}
