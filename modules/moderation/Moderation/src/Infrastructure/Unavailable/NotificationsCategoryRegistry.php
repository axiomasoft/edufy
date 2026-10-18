<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Notifications\CategoryDefinition;
use Moderation\Application\Ports\Notifications\CategoryKey;
use Moderation\Application\Ports\Notifications\CategoryRegistry;
use Moderation\Application\Ports\Notifications\NotificationCategory;

/** A2.4: notifications capability is not available in the moderation service until pending:B5.1; every call throws before any SQL/IO. */
final class NotificationsCategoryRegistry implements CategoryRegistry
{
    public function register(CategoryDefinition $definition): void
    {
        throw new CapabilityUnavailable('moderation.notifications.category_registry.register', 'notifications', 'pending:moderation.notifications.category_registry.register');
    }

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition
    {
        throw new CapabilityUnavailable('moderation.notifications.category_registry.definition', 'notifications', 'pending:moderation.notifications.category_registry.definition');
    }

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void
    {
        throw new CapabilityUnavailable('moderation.notifications.category_registry.assertEmitter', 'notifications', 'pending:moderation.notifications.category_registry.assertEmitter');
    }
}
