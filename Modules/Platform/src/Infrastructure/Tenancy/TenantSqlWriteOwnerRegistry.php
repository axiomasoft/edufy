<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

/** Explicit narrow write owners for TenantSqlGuard (same allowance as historical backtrace seam). */
final class TenantSqlWriteOwnerRegistry
{
    /** @var array<class-string, list<string>> */
    private array $methodsByClass = [];

    /** @param class-string $class */
    public function register(string $class, string ...$methods): void
    {
        $existing = $this->methodsByClass[$class] ?? [];
        $this->methodsByClass[$class] = array_values(array_unique([...$existing, ...$methods]));
    }

    public function allowsFrame(?string $class, string $method): bool
    {
        if ($class === null || $class === '') {
            return false;
        }

        return in_array($method, $this->methodsByClass[$class] ?? [], true);
    }
}
