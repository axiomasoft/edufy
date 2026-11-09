<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Ports;

use Contingent\Contracts\PrescreenPort;

final readonly class UnconfiguredPrescreenPort implements PrescreenPort
{
    public function start(array $verification): array
    {
        // A missing provider must still enter a human review queue.  This is not
        // an approval verdict: the handler records an explicit incomplete flag.
        return ['verdict' => 'allow', 'unconfigured' => true];
    }
}
