<?php

declare(strict_types=1);

namespace Edufy\Sdk\Events;

final readonly class ConsumerRegistration
{
    /** @param class-string $handlerClass */
    public function __construct(
        public string $eventName,
        public int $schemaVersion,
        public string $handlerClass,
        public string $consumerKey,
    ) {}
}
