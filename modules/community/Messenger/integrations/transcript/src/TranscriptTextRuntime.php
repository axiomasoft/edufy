<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Platform\PostgresDeliveryOwner;
use AgenTools\Chatom\Platform\PostgresInbox;
use AgenToolsPlatform\Chatom\TextComposition;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Delivery\DeliveryRepository;

/** Per-channel scoped composition. Reconstructing it reopens only owning stores and current authority. */
final readonly class TranscriptTextRuntime
{
    /** @param \Closure(string):ExecutionContext $context */
    public function __construct(public TextComposition $text, public PostgresInbox $inbox,
        public PostgresDeliveryOwner $owner, public DeliveryRepository $deliveries, public \Closure $context) {}
}
