<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Contracts\CategoryDefinition;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\NotificationCategoryRecord;

final readonly class DatabaseCategoryRegistry implements CategoryRegistry
{
    public function __construct(private ModuleIdentity|false|null $identity = null) {}

    public function register(CategoryDefinition $definition): void
    {
        NotificationsAdmission::require('notifications.categories.synchronize');
        $owner = NotificationsAdmission::resolve($this->identity, \Notifications\Application\Categories\ModuleIdentity::class)->caller();
        $values = [
            'owner_module' => $owner, 'is_crisis_floor' => $definition->isCrisisFloor,
            'default_enabled' => $definition->defaultEnabled, 'allowed_channels' => array_map(static fn (NotificationChannel $channel): string => $channel->value, $definition->allowedChannels),
            'description' => $definition->description, 'is_active' => $definition->isActive,
        ];
        $row = NotificationCategoryRecord::query()->firstOrCreate(['key' => $definition->key->value], $values);
        if ($row->owner_module !== $owner || ($row->is_crisis_floor && ! $definition->isCrisisFloor)) {
            throw new \LogicException('Category registration cannot change its owner or weaken a crisis floor.');
        }
        $row->update($values);
    }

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
