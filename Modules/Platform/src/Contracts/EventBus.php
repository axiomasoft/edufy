<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface EventBus
{
    /** Вызывать в транзакции доменной записи на default connection. */
    public function publish(DomainEvent $event): void;
}
