<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Outbox\InboxDeduplicator as CarrierInbox;

/** Platform inbox table. process() stays on this type so a handler cannot inherit relay scope. */
final readonly class InboxDeduplicator
{
    private CarrierInbox $inbox;

    public function __construct()
    {
        $this->inbox = new CarrierInbox('domain_event_inbox');
    }

    public function process(EventEnvelopeData $event, string $consumerKey, callable $handler): bool
    {
        return $this->inbox->process($event, $consumerKey, $handler);
    }
}
