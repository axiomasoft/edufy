<?php

declare(strict_types=1);

namespace Journal\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class FinalMarkFinalized extends DomainEvent
{
    public static function name(): string
    {
        return 'journal.final_mark.finalized';
    }
}
