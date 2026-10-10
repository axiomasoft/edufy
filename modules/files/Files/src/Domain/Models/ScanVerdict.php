<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $file_version_id
 * @property int $revision
 * @property string $verdict
 * @property CarbonImmutable $created_at
 */
#[Table(name: 'att_scan_verdicts')]
final class ScanVerdict extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
