<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryRegistrar (owner: notifications); disposition pending:D2.1 (A2.4). */
interface CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void;
}
