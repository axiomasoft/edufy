<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Files\Database\Factories\FileFactory;
use Files\Domain\Enums\AttachmentKind;
use Files\Domain\Enums\FileVisibility;
use Files\Domain\Enums\ScanStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

#[Table(name: 'att_files')]
final class File extends Model
{
    /** @use HasFactory<FileFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = ['retention_hold_until', 'retention_hold_reason', 'scan_status', 'visibility'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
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
