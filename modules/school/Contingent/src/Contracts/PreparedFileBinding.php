<?php

declare(strict_types=1);

namespace Contingent\Contracts;

/** Commits the prepared Files operation on the caller's existing owner connection. */
interface PreparedFileBinding
{
    public function stored(string $objectType, string $objectId, string $operationId, string $requestHash): ?string;

    public function commit(string $actorId, string $objectType, string $objectId, string $scopeType, ?string $scopeId, string $operationId, int $expectedRevision, string $requestHash): void;

    public function retry(callable $command): mixed;
}
