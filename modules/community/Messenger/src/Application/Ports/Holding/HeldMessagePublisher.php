<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Holding;

use Messenger\Domain\Models\HeldMessage;

interface HeldMessagePublisher
{
    public function releaseHeld(string $heldId): HeldMessage;
}
