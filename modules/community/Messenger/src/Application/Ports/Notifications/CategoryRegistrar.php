<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryRegistrar (owner: notifications); owning notifications protocol unavailable. */
interface CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void;
}
