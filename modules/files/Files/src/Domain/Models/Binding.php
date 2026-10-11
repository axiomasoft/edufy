<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $prepared_id
 * @property string $file_version_id
 * @property string $object_type
 * @property string $object_id
 * @property string $actor_account_id
 * @property string $caller_service
 * @property string $scope_type
 * @property string|null $scope_id
 * @property string $purpose
 * @property int|null $object_revision
 * @property int $version_number
 * @property int $scan_revision
 * @property CarbonImmutable $bound_at
 * @property CarbonImmutable|null $revoked_at
 */
#[Table(name: 'att_bindings')]
final class Binding extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'object_revision' => 'integer',
            'version_number' => 'integer',
            'scan_revision' => 'integer',
            'bound_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}
