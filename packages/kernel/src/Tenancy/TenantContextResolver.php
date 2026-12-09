<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use LogicException;
use UnderflowException;

final class TenantContextResolver implements TenantContext
{
    /** @var list<TenantKey> */
    private array $stack = [];

    public function push(TenantKey $key): void
    {
        $this->stack[] = $key;
    }

    public function pop(): void
    {
        if (array_pop($this->stack) === null) {
            throw new UnderflowException('tenant_context_stack_empty');
        }
    }

    public function depth(): int
    {
        return count($this->stack);
    }

    public function currentOrNull(): ?TenantKey
    {
        return $this->stack[array_key_last($this->stack)] ?? null;
    }

    public function key(): TenantKey
    {
        return $this->currentOrNull() ?? throw new LogicException('Школьный или платформенный контекст должен быть задан явно.');
    }

    public function isPlatform(): bool
    {
        return $this->currentOrNull()?->isPlatform() ?? false;
    }

    public function assertKey(TenantKey $key): void
    {
        $current = $this->key();
        if ($current->type !== $key->type || $current->id !== $key->id) {
            throw new LogicException('Доступ к другому контуру запрещён.');
        }
    }

    public function runFor(TenantKey $key, callable $operation): mixed
    {
        $previous = $this->stack;
        $this->push($key);

        try {
            return $operation();
        } finally {
            if ($this->stack !== []) {
                $this->pop();
            }
            // Legacy operations may call clear() while the temporary key is installed.
            $this->stack = $previous;
        }
    }

    public function clear(): void
    {
        $this->stack = [];
    }
}
