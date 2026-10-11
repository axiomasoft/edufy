<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

interface TenantContext
{
    public function key(): TenantKey;

    public function isPlatform(): bool;

    public function assertKey(TenantKey $key): void;

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    public function runFor(TenantKey $key, callable $operation): mixed;

    public function clear(): void;
}
