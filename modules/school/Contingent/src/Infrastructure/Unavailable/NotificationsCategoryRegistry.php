<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable;

use Contingent\Application\Ports\Notifications\CategoryDefinition;
use Contingent\Application\Ports\Notifications\CategoryKey;
use Contingent\Application\Ports\Notifications\CategoryRegistry;
use Contingent\Application\Ports\Notifications\NotificationCategory;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: notifications capability is not available in the school service until pending:B5.1; every call throws before any SQL/IO. */
final class NotificationsCategoryRegistry implements CategoryRegistry
{
    public function register(CategoryDefinition $definition): void
    {
        throw new CapabilityUnavailable('school.notifications.category_registry.register', 'notifications', 'pending:school.notifications.category_registry.register');
    }

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition
    {
        throw new CapabilityUnavailable('school.notifications.category_registry.definition', 'notifications', 'pending:school.notifications.category_registry.definition');
    }

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void
    {
        throw new CapabilityUnavailable('school.notifications.category_registry.assertEmitter', 'notifications', 'pending:school.notifications.category_registry.assertEmitter');
    }
}
