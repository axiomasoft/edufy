<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface CarrierInventory
{
    public function assertReady(): void;
}
