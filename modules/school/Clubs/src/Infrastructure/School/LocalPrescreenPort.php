<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\School\PrescreenPort;
use Contingent\Contracts\PrescreenPort as OwnerPort;

final readonly class LocalPrescreenPort implements PrescreenPort
{
    public function __construct(private OwnerPort $port) {}

    public function start(array $verification): array
    {
        return $this->port->start(verification: $verification);
    }
}
