<?php

declare(strict_types=1);

namespace Notifications\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Notifications\Domain\Enums\NotificationChannel;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $recipient_id
 * @property string $notification_id
 * @property \DateTimeImmutable $notification_created_at
 * @property string|null $school_id
 * @property NotificationChannel $channel
 * @property string|null $parent_visibility
 * @property string|null $visibility_entity_id
 * @property int $attempts
 */
#[Table(name: 'notification_delivery_intents')]
final class NotificationDeliveryIntent extends Model
{
    use BelongsToSchool, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'channel' => NotificationChannel::class,
            'notification_created_at' => 'immutable_datetime',
            'window_starts_at' => 'immutable_datetime',
            'window_ends_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'claimed_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }
}
