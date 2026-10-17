<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * C4.2 U1: durable intent of a paid AI run (pending_reserve → reserved | rejected | reserve_unknown → …).
 *
 * @property string $id
 * @property string $operation_id
 * @property string $school_id
 * @property string|null $task_id
 * @property string $agent_code
 * @property string $account_ref
 * @property int $amount_minor
 * @property string|null $consent_ref
 * @property string|null $data_ref
 * @property string $state
 * @property string|null $reservation_id
 * @property CarbonImmutable|null $lease_expires_at
 * @property string|null $reason
 * @property string|null $settlement_action
 * @property string|null $settlement_operation_id
 * @property string|null $settlement_outcome
 * @property bool $reconcile_enabled
 * @property int $reconcile_attempts
 * @property CarbonImmutable|null $reconcile_after
 * @property string|null $reconcile_token
 * @property string|null $reconcile_error
 * @property int $attempts
 * @property array|null $lease_maintenance
 */
#[Table(name: 'ai_run_intents')]
final class AiRunIntent extends Model
{
    use HasUuids;

    public const PENDING = 'pending_reserve';

    public const UNKNOWN = 'reserve_unknown';

    public const RESERVED = 'reserved';

    public const REJECTED = 'rejected';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'lease_maintenance' => 'array',
            'reconcile_enabled' => 'boolean',
            'reconcile_after' => 'immutable_datetime',
            'reconcile_attempts' => 'integer',
            'amount_minor' => 'integer',
            'attempts' => 'integer',
            'lease_expires_at' => 'immutable_datetime',
        ];
    }
}
