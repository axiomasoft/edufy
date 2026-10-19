<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $request_id
 * @property string $command_id
 * @property string $owner
 * @property int $version
 * @property string $disposition
 * @property string|null $operation_id
 * @property list<string>|null $entry_ids
 * @property CarbonImmutable|null $deleted_at
 */
#[Table(name: 'lifecycle_acknowledgements')]
final class LifecycleAcknowledgement extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'entry_ids' => 'array',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
