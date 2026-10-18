<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Notifications\CategoryDefinition;
use Journal\Application\Ports\Notifications\CategoryKey;
use Journal\Application\Ports\Notifications\CategoryRegistry;
use Journal\Application\Ports\Notifications\NotificationCategory;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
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
