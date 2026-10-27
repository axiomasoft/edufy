<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Notifications\Contracts\CategoryDefinition;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\NotificationCategoryRecord;

final readonly class DatabaseCategoryRegistry implements CategoryRegistry
{
    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition
    {
        $row = $this->active(category: $category);

        return new CategoryDefinition(key: new CategoryKey($row->key), allowedChannels: array_map(static fn (string $channel): NotificationChannel => NotificationChannel::from($channel), $row->allowed_channels), description: $row->description, isCrisisFloor: $row->is_crisis_floor, defaultEnabled: $row->default_enabled, isActive: $row->is_active);
    }

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void
    {
        if ($this->active(category: $category)->owner_module !== $moduleShort) {
            throw new \LogicException('Notification category belongs to another producer module.');
        }
    }

    private function active(NotificationCategory|CategoryKey $category): NotificationCategoryRecord
    {
        $row = NotificationCategoryRecord::query()->where('key', $category->value)->first();
        if ($row === null || ! $row->is_active) {
            throw new \LogicException('Unknown or inactive notification category.');
        }

        return $row;
    }
}
