<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryRegistrar (owner: notifications); owning protocol not configured. */
interface CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void;
}
