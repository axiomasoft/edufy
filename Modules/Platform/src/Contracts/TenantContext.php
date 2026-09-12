<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface TenantContext
{
    public function schoolId(): ?string;

    public function isPlatform(): bool;

    public function assertSchool(?string $schoolId): void;

    public function runForSchool(string $schoolId, callable $operation): mixed;

    public function runPlatform(callable $operation): mixed;

    public function clear(): void;
}
