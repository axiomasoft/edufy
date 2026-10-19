<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryRegistrar (owner: notifications); owning Notifications protocol pending. */
interface CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void;
}
