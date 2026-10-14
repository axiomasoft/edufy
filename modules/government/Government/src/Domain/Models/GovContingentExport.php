<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * C2.2: a released contingent export whose bytes are stored in Files (file_id null until Files accepted them).
 *
 * @property string $id
 * @property string $school_id
 * @property string $ministry_id
 * @property string $requested_by
 * @property string $format
 * @property string $sha256
 * @property int $size_bytes
 * @property string|null $file_id
 */
#[Table(name: 'gov_contingent_exports')]
final class GovContingentExport extends Model
{
    use HasUuids;

    public const string OBJECT_TYPE = 'contingent_export';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}
