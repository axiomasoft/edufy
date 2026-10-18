<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\Notifications\CategoryDefinition;
use Clubs\Application\Ports\Notifications\CategoryKey;
use Clubs\Application\Ports\Notifications\CategoryRegistry;
use Clubs\Application\Ports\Notifications\NotificationCategory;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class NotificationsCategoryRegistry implements CategoryRegistry
{
    public function register(CategoryDefinition $definition): void
    {
        throw new CapabilityUnavailable('academy.notifications.category_registry.register', 'notifications', 'pending:academy.notifications.category_registry.register');
    }

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition
    {
        throw new CapabilityUnavailable('academy.notifications.category_registry.definition', 'notifications', 'pending:academy.notifications.category_registry.definition');
    }

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void
    {
        throw new CapabilityUnavailable('academy.notifications.category_registry.assertEmitter', 'notifications', 'pending:academy.notifications.category_registry.assertEmitter');
    }
}
