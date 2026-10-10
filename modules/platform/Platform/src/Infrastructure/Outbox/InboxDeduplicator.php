<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

final readonly class InboxDeduplicator extends \Edufy\Outbox\InboxDeduplicator
{
    public function __construct()
    {
        parent::__construct('domain_event_inbox');
    }
}
