<?php

declare(strict_types=1);

namespace Platform\Domain\Settings;

use Closure;
use LogicException;
use Platform\Contracts\TenantContext;

/** Владелец носителя регистрирует проверку доступа до активации ступени. */
final class SettingsScopeRegistry
{
    /** @var array<string, Closure> */
    private array $checks = [];

    public function register(string $level, callable $authorize): void
    {
        if (in_array($level, ['school', 'platform'], true) || isset($this->checks[$level])) {
            throw new LogicException('Проверка доступа ступени уже зарегистрирована или принадлежит Platform.');
        }

        $this->checks[$level] = Closure::fromCallable($authorize);
    }

    public function authorize(string $level, ?string $scopeId, TenantContext $tenant): void
    {
        $tenant->schoolId();

        if ($level === 'platform') {
            return;
        }

        if ($level === 'school') {
            $tenant->assertSchool($scopeId);

            return;
        }

        if (! isset($this->checks[$level]) || ($this->checks[$level])($scopeId, $tenant->schoolId(), $tenant->isPlatform()) !== true) {
            throw new LogicException('Носитель ступени не зарегистрировал доступ к этому контуру.');
        }
    }
}
