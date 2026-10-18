<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryRegistrar (owner: notifications); owner protocol integration pending. */
interface CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void;
}
