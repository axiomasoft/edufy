<?php

declare(strict_types=1);

namespace Edufy\Outbox;

/** Local durable stand-in for work that must not run under the delivery lock. The kind string is opaque. */
final readonly class DeferredIntent
{
    public function __construct(public string $kind, public string $idempotencyKey) {}
}
