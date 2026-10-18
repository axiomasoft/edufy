<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Notifications\CategoryDefinition;
use Government\Application\Ports\Notifications\CategoryKey;
use Government\Application\Ports\Notifications\CategoryRegistry;
use Government\Application\Ports\Notifications\NotificationCategory;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class NotificationsCategoryRegistry implements CategoryRegistry
{
    public function register(CategoryDefinition $definition): void
    {
        throw new CapabilityUnavailable('government.notifications.category_registry.register', 'notifications', 'pending:government.notifications.category_registry.register');
    }

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition
    {
        throw new CapabilityUnavailable('government.notifications.category_registry.definition', 'notifications', 'pending:government.notifications.category_registry.definition');
    }

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void
    {
        throw new CapabilityUnavailable('government.notifications.category_registry.assertEmitter', 'notifications', 'pending:government.notifications.category_registry.assertEmitter');
    }
}
