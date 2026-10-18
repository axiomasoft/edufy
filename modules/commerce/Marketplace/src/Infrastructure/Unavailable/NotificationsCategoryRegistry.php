<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Notifications\CategoryDefinition;
use Marketplace\Application\Ports\Notifications\CategoryKey;
use Marketplace\Application\Ports\Notifications\CategoryRegistry;
use Marketplace\Application\Ports\Notifications\NotificationCategory;

/** A2.4: notifications capability is not available in the commerce service until pending:B5.1; every call throws before any SQL/IO. */
final class NotificationsCategoryRegistry implements CategoryRegistry
{
    public function register(CategoryDefinition $definition): void
    {
        throw new CapabilityUnavailable('commerce.notifications.category_registry.register', 'notifications', 'pending:commerce.notifications.category_registry.register');
    }

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition
    {
        throw new CapabilityUnavailable('commerce.notifications.category_registry.definition', 'notifications', 'pending:commerce.notifications.category_registry.definition');
    }

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void
    {
        throw new CapabilityUnavailable('commerce.notifications.category_registry.assertEmitter', 'notifications', 'pending:commerce.notifications.category_registry.assertEmitter');
    }
}
