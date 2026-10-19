<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryRegistry (owner: notifications); owner protocol integration pending. */
interface CategoryRegistry
{
    /** Owner is derived from the registered module's calling class, never request data. */
    public function register(CategoryDefinition $definition): void;

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition;

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void;
}
