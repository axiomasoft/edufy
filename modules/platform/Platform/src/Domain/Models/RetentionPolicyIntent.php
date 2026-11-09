<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** @internal Durable policy custody; completion is controlled by PolicyDestructiveIntents. */
#[Table(name: 'retention_policy_intents')]
final class RetentionPolicyIntent extends Model
{
    use BelongsToTenant;

    protected $primaryKey = 'operation_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['scope_ids' => 'array', 'guards' => 'array', 'retention_days' => 'integer'];
    }
}
