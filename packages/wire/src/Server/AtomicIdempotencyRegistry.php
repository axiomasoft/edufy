<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

/** Only local database effects may run here. Current owner authorization precedes this boundary. */
interface AtomicIdempotencyRegistry extends IdempotencyRegistry
{
    /** @param callable(): WireResponse $operation */
    public function runCommand(string $caller, string $operationId, callable $operation): WireResponse;
}
