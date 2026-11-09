<?php

declare(strict_types=1);

namespace AiCore\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class CreditBijectionRepair extends DomainEvent
{
    public static function name(): string
    {
        return 'aicore.credit.bijection_repair';
    }
}
