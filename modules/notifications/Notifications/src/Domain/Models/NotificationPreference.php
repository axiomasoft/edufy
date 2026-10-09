<?php

declare(strict_types=1);

namespace Notifications\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Database\Factories\NotificationPreferenceFactory;
use Notifications\Infrastructure\Casts\CategoryCast;
use Edufy\Kernel\Lifecycle\PersonalData;

/**
 * @property string $id
 * @property string $user_id
 * @property NotificationCategory|CategoryKey $category
 * @property NotificationChannel $channel
 * @property bool $is_enabled
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'ntf_preferences')]
final class NotificationPreference extends Model
{
    /** @use HasFactory<NotificationPreferenceFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(function (self $preference): void {
            if (! array_key_exists('is_enabled', $preference->getAttributes())) {
                $category = $preference->category;
                $preference->is_enabled = app(CategoryRegistry::class)->definition(category: $category)->defaultEnabled;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'category' => CategoryCast::class,
            'channel' => NotificationChannel::class,
            'is_enabled' => 'boolean',
        ];
    }

    protected static function newFactory(): NotificationPreferenceFactory
    {
        return NotificationPreferenceFactory::new();
    }
}
