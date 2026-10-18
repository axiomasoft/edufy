<?php

declare(strict_types=1);

namespace Government\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryRegistry (owner: notifications); calls stay within the notifications owner boundary. */
interface CategoryRegistry
{
    /** Owner is derived from the registered module's calling class, never request data. */
    public function register(CategoryDefinition $definition): void;

    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition;

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void;
}
