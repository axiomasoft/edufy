<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Events\EventEnvelopeData;

/** A local handler that records an intent inside the delivery transaction and performs the effect later. */
interface RecordsIntent
{
    public function intent(EventEnvelopeData $event): DeferredIntent;
}
