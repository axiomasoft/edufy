<?php

declare(strict_types=1);

namespace Notifications\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Infrastructure\Casts\CategoryCast;

/**
 * @property string $id
 * @property string $recipient_id
 * @property string|null $notification_id
 * @property CarbonImmutable|null $notification_created_at
 * @property string|null $school_id
 * @property string $school_key
 * @property NotificationChannel $channel
 * @property string|null $parent_visibility
 * @property string|null $visibility_entity_id
 * @property CarbonImmutable $window_starts_at
 * @property CarbonImmutable $window_ends_at
 * @property CarbonImmutable $due_at
 * @property string $kind
 * @property string $dedup_key
 * @property NotificationCategory|CategoryKey|null $category
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property CarbonImmutable|null $claimed_at
 * @property string|null $claim_token
 * @property CarbonImmutable|null $delivered_at
 * @property string|null $driver_ack
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'recipient_id')]
#[Table(name: 'notification_delivery_intents')]
final class NotificationDeliveryIntent extends Model
{
    use BelongsToSchool, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'channel' => NotificationChannel::class,
            'category' => CategoryCast::class,
            'payload' => 'array',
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
