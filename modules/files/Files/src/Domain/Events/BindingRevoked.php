<?php

declare(strict_types=1);

namespace Files\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class BindingRevoked extends DomainEvent
{
    public static function name(): string
    {
        return 'files.binding.revoked';
    }
}
