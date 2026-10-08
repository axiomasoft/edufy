<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationCategory;

/** @implements CastsAttributes<NotificationCategory|CategoryKey|null, NotificationCategory|CategoryKey|string|null> */
final class CategoryCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): NotificationCategory|CategoryKey|null
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw new \LogicException('Invalid stored notification category.');
        }

        return NotificationCategory::tryFrom($value) ?? new CategoryKey($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof NotificationCategory || $value instanceof CategoryKey ? $value->value : $value;
    }
}
