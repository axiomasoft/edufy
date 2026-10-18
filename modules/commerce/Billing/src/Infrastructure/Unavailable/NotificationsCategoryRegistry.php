<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Unavailable;

use Billing\Application\Ports\Notifications\CategoryDefinition;
use Billing\Application\Ports\Notifications\CategoryKey;
use Billing\Application\Ports\Notifications\CategoryRegistry;
use Billing\Application\Ports\Notifications\NotificationCategory;
use Edufy\Runtime\CapabilityUnavailable;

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
