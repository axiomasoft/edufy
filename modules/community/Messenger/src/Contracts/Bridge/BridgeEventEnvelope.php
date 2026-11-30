<?php

declare(strict_types=1);

namespace Messenger\Contracts\Bridge;

use DateTimeImmutable;

final readonly class BridgeEventEnvelope
{
    public function __construct(
        public string $eventId,
        public string $event,
        public string $subjectPublicId,
        public DateTimeImmutable $occurredAt,
        public string $scope,
    ) {}
}
