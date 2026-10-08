<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Closure;
use LogicException;

/** Explicit narrow write owners for TenantSqlGuard (same allowance as historical backtrace seam). */
final class TenantSqlWriteOwnerRegistry
{
    /** @var array<class-string, list<string>> */
    private array $methodsByClass = [];

    public function __construct(private readonly ?Closure $allowsClass = null) {}

    /** @param class-string $class */
    public function register(string $class, string ...$methods): void
    {
        if ($this->allowsClass === null || ($this->allowsClass)($class) !== true || $methods === [] || in_array('', $methods, true)) {
            throw new LogicException('SQL write owner requires named methods on a selected-owner class.');
        }
        $existing = $this->methodsByClass[$class] ?? [];
        if (count($methods) !== count(array_unique($methods)) || array_intersect($methods, $existing) !== []) {
            throw new LogicException('SQL write-owner methods must be unique.');
        }
        $this->methodsByClass[$class] = [...$existing, ...$methods];
    }

    public function allowsFrame(?string $class, string $method): bool
    {
        if ($class === null || $class === '') {
            return false;
        }

        return in_array($method, $this->methodsByClass[$class] ?? [], true);
    }

    public function snapshot(): array
    {
        $result = $this->methodsByClass;
        ksort($result);
        foreach ($result as &$methods) {
            sort($methods);
        }

        return $result;
    }
}
