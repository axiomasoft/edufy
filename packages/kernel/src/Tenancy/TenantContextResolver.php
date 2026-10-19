<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use LogicException;

final class TenantContextResolver implements TenantContext
{
    private ?TenantKey $key = null;

    public function key(): TenantKey
    {
        if ($this->key === null) {
            throw new LogicException('Школьный или платформенный контекст должен быть задан явно.');
        }

        return $this->key;
    }

    public function isPlatform(): bool
    {
        return $this->key?->isPlatform() ?? false;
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
        $previous = $this->key;
        $this->key = $key;

        try {
            return $operation();
        } finally {
            $this->key = $previous;
        }
    }

    public function clear(): void
    {
        $this->key = null;
    }
}
