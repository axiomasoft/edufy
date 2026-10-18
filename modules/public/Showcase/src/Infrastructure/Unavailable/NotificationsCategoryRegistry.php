<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Application\Ports\Notifications\CategoryDefinition;
use Showcase\Application\Ports\Notifications\CategoryKey;
use Showcase\Application\Ports\Notifications\CategoryRegistry;
use Showcase\Application\Ports\Notifications\NotificationCategory;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class NotificationsCategoryRegistry implements CategoryRegistry
{
    public function register(CategoryDefinition $definition): void
    {
        throw new CapabilityUnavailable('public.notifications.category_registry.register', 'notifications', 'pending:public.notifications.category_registry.register');
    }

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition
    {
        throw new CapabilityUnavailable('public.notifications.category_registry.definition', 'notifications', 'pending:public.notifications.category_registry.definition');
    }

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void
    {
        throw new CapabilityUnavailable('public.notifications.category_registry.assertEmitter', 'notifications', 'pending:public.notifications.category_registry.assertEmitter');
    }
}
