<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use LogicException;
use Platform\Contracts\TenantContext;

final class TenantContextResolver implements TenantContext
{
    private ?string $school = null;

    private bool $platform = false;

    public function schoolId(): ?string
    {
        if ($this->school === null && ! $this->platform) {
            throw new LogicException('Школьный или платформенный контекст должен быть задан явно.');
        }

        return $this->school;
    }

    public function isPlatform(): bool
    {
        return $this->platform;
    }

    public function assertSchool(?string $schoolId): void
    {
        if ($this->schoolId() !== $schoolId) {
            throw new LogicException('Доступ к другой школе запрещён.');
        }
    }

    public function runForSchool(string $schoolId, callable $operation): mixed
    {
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $schoolId)) {
            throw new LogicException('Контекст школы требует UUID.');
        }

        return $this->run(schoolId: $schoolId, platform: false, operation: $operation);
    }

    public function runPlatform(callable $operation): mixed
    {
        return $this->run(schoolId: null, platform: true, operation: $operation);
    }

    public function clear(): void
    {
        $this->school = null;
        $this->platform = false;
    }

    private function run(?string $schoolId, bool $platform, callable $operation): mixed
    {
        $previous = [$this->school, $this->platform];
        $this->school = $schoolId;
        $this->platform = $platform;

        try {
            return $operation();
        } finally {
            [$this->school, $this->platform] = $previous;
        }
    }
}
