<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Notifications\CategoryDefinition;
use Messenger\Application\Ports\Notifications\CategoryKey;
use Messenger\Application\Ports\Notifications\CategoryRegistry;
use Messenger\Application\Ports\Notifications\NotificationCategory;

/** A2.5: notifications capability is not available in the community service until pending:B5.1; every call throws before any SQL/IO. */
final class NotificationsCategoryRegistry implements CategoryRegistry
{
    public function register(CategoryDefinition $definition): void
    {
        throw new CapabilityUnavailable('community.notifications.category_registry.register', 'notifications', 'pending:community.notifications.category_registry.register');
    }

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition
    {
        throw new CapabilityUnavailable('community.notifications.category_registry.definition', 'notifications', 'pending:community.notifications.category_registry.definition');
    }

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void
    {
        throw new CapabilityUnavailable('community.notifications.category_registry.assertEmitter', 'notifications', 'pending:community.notifications.category_registry.assertEmitter');
    }
}
