<?php

declare(strict_types=1);

namespace Notifications\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationCategory;
use Notifications\Database\Factories\NotificationFactory;
use Notifications\Infrastructure\Casts\CategoryCast;

/**
 * @property string $id
 * @property string $type
 * @property string $notifiable_type
 * @property string $notifiable_id
 * @property array<string, mixed> $data
 * @property CarbonImmutable|null $read_at
 * @property bool $delivered_in_digest
 * @property NotificationCategory|CategoryKey $category
 * @property string|null $school_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'notifiable_id')]
#[Table(name: 'notifications')]
final class Notification extends Model
{
    /** @use HasFactory<NotificationFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'category' => CategoryCast::class,
            'data' => 'array',
            'read_at' => 'immutable_datetime',
            'delivered_in_digest' => 'boolean',
        ];
    }

    protected static function newFactory(): NotificationFactory
    {
        return NotificationFactory::new();
    }
}
