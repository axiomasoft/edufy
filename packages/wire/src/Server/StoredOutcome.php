<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

/** Terminal reply remembered for (caller_service, operation_id) together with the input hash it answered. */
final readonly class StoredOutcome
{
    /** @param array<string, mixed> $body */
    public function __construct(public string $inputHash, public int $status, public array $body, public ?string $authorizationBinding = null) {}

    public function matchesFingerprint(InputFingerprint $fingerprint): bool
    {
        return $fingerprint->matchesStored($this->inputHash);
    }
}
