<?php

declare(strict_types=1);

namespace Messenger\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Messenger\Database\Factories\BridgeEventFactory;
use Messenger\Domain\Enums\BridgeEventStatus;

/**
 * @property string $event_id
 * @property string $event
 * @property string $subject_public_id
 * @property CarbonImmutable $occurred_at
 * @property BridgeEventStatus $status
 * @property string|null $chatom_message_ref
 * @property CarbonImmutable|null $processed_at
 * @property CarbonImmutable $created_at
 */
#[PersonalData(subject: 'subject_public_id')]
#[Table(name: 'msg_bridge_events')]
final class BridgeEvent extends Model
{
    /** @use HasFactory<BridgeEventFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $primaryKey = 'event_id';

    protected $guarded = [];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'status' => BridgeEventStatus::class,
            'occurred_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): BridgeEventFactory
    {
        return BridgeEventFactory::new();
    }
}
