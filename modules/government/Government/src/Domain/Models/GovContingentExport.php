<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * C2.2: an export intent. Its exact Files version ID is reserved before IO; only the ready phase allows download.
 *
 * @property string $id
 * @property string $school_id
 * @property string $ministry_id
 * @property string $requested_by
 * @property string $format
 * @property string $sha256
 * @property int $size_bytes
 * @property string|null $file_id
 * @property string $phase
 * @property string $outcome
 * @property string|null $request_sha256
 * @property array<string, string>|null $operation_ids
 * @property list<string>|null $basis_ids
 */
#[Table(name: 'gov_contingent_exports')]
final class GovContingentExport extends Model
{
    use HasUuids;

    public const string OBJECT_TYPE = 'contingent_export';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'basis_ids' => 'array', 'operation_ids' => 'array', 'lease_until' => 'immutable_datetime'];
    }
}
