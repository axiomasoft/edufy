<?php

declare(strict_types=1);

namespace Government\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryRegistrar (owner: notifications); calls stay within the notifications owner boundary. */
interface CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void;
}
