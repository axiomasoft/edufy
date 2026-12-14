<?php

declare(strict_types=1);

namespace AiCore\Contracts\Observations;

interface HumanHandoffRepositoryPort
{
    /** @param array<string, mixed> $record */
    public function prepare(array $record, string $actorId): void;

    /** @return array<string, mixed> */
    public function find(string $tenantScope, string $handoffKey): array;

    /** @return array<string, mixed> */
    public function transition(string $tenantScope, string $handoffKey, string $from, string $to, string $actorId, ?string $receiptId = null): array;

    /** @return array{assignment_version: int, claim_token: string} */
    public function claim(string $tenantScope, string $handoffKey, string $teacherId, int $expectedVersion, int $leaseSeconds): array;

    public function submitResponse(string $tenantScope, string $handoffKey, string $teacherId, string $claimToken, int $version, string $response): string;

    /** @return array<string, mixed> */
    public function withdraw(string $tenantScope, string $handoffKey, string $actorId): array;
}
