<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryRegistrar (owner: notifications); disposition pending:B5.1 (A2.5). */
interface CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void;
}
