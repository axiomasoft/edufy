<?php

declare(strict_types=1);

namespace Edufy\Outbox\Worker;

/**
 * Value object representing a monotonic table-backed worker lease (zero session advisory locks, S09).
 */
final readonly class WorkerLease
{
    public function __construct(
        public string $leaseName,
        public string $holderId,
        public int $fencingToken,
        public int $expiresAtUnixMs,
    ) {}

    #[\NoDiscard]
    public function isValidAt(int $nowUnixMs): bool
    {
        return $this->expiresAtUnixMs > $nowUnixMs;
    }
}
