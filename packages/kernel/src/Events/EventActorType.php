<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

/** Actor category recorded on a domain event envelope. */
enum EventActorType: string
{
    case User = 'user';
    case System = 'system';
    case Agent = 'agent';
}
