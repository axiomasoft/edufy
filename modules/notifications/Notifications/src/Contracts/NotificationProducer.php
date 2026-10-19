<?php

declare(strict_types=1);

namespace Notifications\Contracts;

interface NotificationProducer
{
    public function module(): string;
}
