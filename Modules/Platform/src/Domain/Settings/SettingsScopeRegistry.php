<?php

declare(strict_types=1);

namespace Platform\Domain\Settings;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\SettingsScopeRegistrar;
use Platform\Contracts\TenantContext;

/** Владелец носителя регистрирует проверку доступа до активации ступени. */
final class SettingsScopeRegistry implements SettingsScopeRegistrar
{
    /** @var array<string, Closure(?string, ?string, bool): bool> */
    private array $checks = [];

    /** @var array<string, Closure(string): array<string, string>> */
    private array $parents = [];

    public function registerScope(string $level, callable $authorize): void
    {
        $this->register(level: $level, authorize: $authorize);
    }

    public function registerParents(string $level, callable $parents): void
    {
        if (isset($this->parents[$level]) || $level === 'platform') {
            throw new LogicException('Parents already registered or unavailable.');
        }
        /** @var Closure(string): array<string, string> $callback */
        $callback = Closure::fromCallable($parents);
        $this->parents[$level] = $callback;
    }

    /** @param array<string, string> $ids
     * @return array<string, string> */
    public function chain(array $ids, TenantContext $tenant): array
    {
        $school = $tenant->schoolId();
        if (isset($ids['school'])) {
            $tenant->assertSchool($ids['school']);
        } elseif ($school !== null) {
            $ids['school'] = $school;
        }
        if (DB::transactionLevel() > 0) {
            foreach (['school', 'region'] as $level) {
                if (isset($ids[$level])) {
                    DB::select(query: 'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))', bindings: ['settings-ancestry:'.$level.':'.$ids[$level]]);
                }
            }
        }
        foreach ($ids as $level => $id) {
            $this->authorize(level: $level, scopeId: $id, tenant: $tenant);
        }
        $visited = [];
        $walk = function (string $level, string $id) use (&$walk, &$ids, &$visited): void {
            if (isset($visited[$level])) {
                throw new LogicException('Cyclic scope ancestry.');
            }
            $visited[$level] = true;
            if (in_array($level, ['school', 'region'], true) && DB::transactionLevel() > 0) {
                DB::select(query: 'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))', bindings: ['settings-ancestry:'.$level.':'.$id]);
            }
            $parents = isset($this->parents[$level]) ? ($this->parents[$level])($id) : [];
            if ($level === 'school' && isset($this->parents[$level])) {
                foreach (['country', 'region'] as $territory) {
                    if (isset($ids[$territory]) && ! isset($parents[$territory])) {
                        throw new LogicException('School has no verified territorial parent.');
                    }
                }
            }
            foreach ($parents as $parent => $parentId) {
                if (isset($ids[$parent]) && $ids[$parent] !== $parentId) {
                    throw new LogicException('Scope parent does not match the verified owner.');
                }
                $ids[$parent] = $parentId;
                $walk($parent, $parentId);
            }
            unset($visited[$level]);
        };
        if (isset($ids['school'])) {
            $walk('school', $ids['school']);
        } elseif (isset($ids['region'])) {
            $walk('region', $ids['region']);
        }

        return $ids;
    }

    public function register(string $level, callable $authorize): void
    {
        if (in_array($level, ['school', 'platform'], true) || isset($this->checks[$level])) {
            throw new LogicException('Проверка доступа ступени уже зарегистрирована или принадлежит Platform.');
        }

        /** @var Closure(?string, ?string, bool): bool $callback */
        $callback = Closure::fromCallable($authorize);
        $this->checks[$level] = $callback;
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
