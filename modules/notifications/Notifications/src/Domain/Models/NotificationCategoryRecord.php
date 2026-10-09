<?php

declare(strict_types=1);

namespace Notifications\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $key
 * @property string $owner_module
 * @property bool $is_crisis_floor
 * @property bool $default_enabled
 * @property list<string> $allowed_channels
 * @property string $description
 * @property bool $is_active
 */
#[Table(name: 'ntf_categories')]
final class NotificationCategoryRecord extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_crisis_floor' => 'boolean', 'default_enabled' => 'boolean', 'allowed_channels' => 'array', 'is_active' => 'boolean'];
    }
}
