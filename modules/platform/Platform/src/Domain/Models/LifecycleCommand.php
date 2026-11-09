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
 * @property string $owner
 * @property int $version
 * @property string $status
 * @property array<string, mixed>|null $checkpoint
 * @property int $attempts
 * @property string|null $disposition
 * @property CarbonImmutable|null $acknowledged_at
 */
#[Table(name: 'lifecycle_commands')]
final class LifecycleCommand extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'attempts' => 'integer',
            'checkpoint' => 'array',
            'dispatched_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
        ];
    }
}
