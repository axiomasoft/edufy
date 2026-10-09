<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

interface TenantContext
{
    public function schoolId(): ?string;

    public function isPlatform(): bool;

    public function assertSchool(?string $schoolId): void;

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    public function runForSchool(string $schoolId, callable $operation): mixed;

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    public function runPlatform(callable $operation): mixed;

    public function clear(): void;
}
