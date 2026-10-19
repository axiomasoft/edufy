<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Events;

use Edufy\Kernel\Events\DomainEvent;

final class ListingPublished extends DomainEvent
{
    public static function name(): string
    {
        return 'marketplace.listing.published';
    }
}
