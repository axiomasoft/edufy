<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Notifications\CategoryDefinition;
use AiCore\Application\Ports\Notifications\CategoryKey;
use AiCore\Application\Ports\Notifications\CategoryRegistry;
use AiCore\Application\Ports\Notifications\NotificationCategory;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: notifications capability is not available in the ai service until pending:D2.1; every call throws before any SQL/IO. */
final class NotificationsCategoryRegistry implements CategoryRegistry
{
    public function register(CategoryDefinition $definition): void
    {
        throw new CapabilityUnavailable('ai.notifications.category_registry.register', 'notifications', 'pending:ai.notifications.category_registry.register');
    }

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition
    {
        throw new CapabilityUnavailable('ai.notifications.category_registry.definition', 'notifications', 'pending:ai.notifications.category_registry.definition');
    }

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void
    {
        throw new CapabilityUnavailable('ai.notifications.category_registry.assertEmitter', 'notifications', 'pending:ai.notifications.category_registry.assertEmitter');
    }
}
