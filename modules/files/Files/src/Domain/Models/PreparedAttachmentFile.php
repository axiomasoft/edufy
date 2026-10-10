<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $prepared_id
 * @property string $file_version_id
 * @property int $expected_version_number
 * @property int $expected_scan_revision
 * @property int $position
 */
#[Table(name: 'att_prepared_attachment_files')]
final class PreparedAttachmentFile extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'expected_version_number' => 'integer',
            'expected_scan_revision' => 'integer',
            'position' => 'integer',
        ];
    }
}
