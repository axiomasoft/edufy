<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $commission_rate
 * @property CarbonImmutable $announced_at
 * @property CarbonImmutable $effective_at
 * @property CarbonImmutable $created_at
 */
#[Table(name: 'mkt_commission_schedule')]
final class MktCommissionScheduleEntry extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'commission_rate' => 'decimal:4',
            'announced_at' => 'immutable_datetime',
            'effective_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
