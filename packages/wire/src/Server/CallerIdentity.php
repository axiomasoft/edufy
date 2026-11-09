<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

/** Authenticated caller service (from the credential, never from a payload field) and its operation allowlist for this owner. */
final readonly class CallerIdentity
{
    /** @param list<string> $operations ids allowed for this caller→owner pair */
    public function __construct(public string $service, public string $slot, public array $operations) {}

    public function may(string $operationId): bool
    {
        return in_array($operationId, $this->operations, true);
    }
}
