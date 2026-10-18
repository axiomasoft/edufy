<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Notifications\CategoryDefinition;
use Government\Application\Ports\Notifications\CategoryKey;
use Government\Application\Ports\Notifications\CategoryRegistry;
use Government\Application\Ports\Notifications\NotificationCategory;

/** A2.5: notifications capability is not available in the government service until pending:B5.1; every call throws before any SQL/IO. */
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
