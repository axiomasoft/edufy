<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $source_id
 * @property int $source_revision
 * @property string $edition_kind
 * @property string $files_owner
 * @property string $file_version_id
 * @property int $version_number
 * @property string $sha256
 * @property int $size_bytes
 * @property string $content_type
 * @property string $custody_receipt_ref
 * @property string $operation_id
 * @property string $input_hash
 * @property string $bound_by
 * @property string $status
 * @property CarbonImmutable $created_at
 */
#[Table(name: 'kb_material_originals')]
final class KbMaterialOriginal extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'source_revision' => 'integer',
            'version_number' => 'integer',
            'size_bytes' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<KbSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(KbSource::class, 'source_id');
    }
}
