<?php

declare(strict_types=1);

namespace Notifications\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Notifications\Database\Factories\NotificationFactory;
use Notifications\Domain\Enums\NotificationCategory;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $type
 * @property bool $delivered_in_digest
 * @property string $id
 * @property string $notifiable_id
 * @property array<string,mixed> $data
 * @property NotificationCategory $category
 * @property string|null $school_id
 * @property Carbon $created_at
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
            'category' => NotificationCategory::class,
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
