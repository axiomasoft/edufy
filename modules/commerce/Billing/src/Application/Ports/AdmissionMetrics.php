<?php

declare(strict_types=1);

namespace Billing\Application\Ports;

/** Admission observations, separate from durable financial custody. */
interface AdmissionMetrics
{
    public function recordDenial(): void;
}
