<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

interface EventBus
{
    /** Вызывать в транзакции доменной записи на default connection. */
    public function publish(DomainEvent $event): void;
}
