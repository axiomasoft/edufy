<?php

declare(strict_types=1);

namespace Platform\Domain\Settings;

use Closure;
use Edufy\Kernel\Settings\LocalSettingsScopeRegistry;
use Illuminate\Support\Facades\DB;
use LogicException;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;

/** Владелец носителя регистрирует проверку доступа до активации ступени. */
final class SettingsScopeRegistry implements SettingsScopeRegistrar
{
    public function __construct(private readonly LocalSettingsScopeRegistry $declarations = new LocalSettingsScopeRegistry) {}

    public function registerScope(string $level, callable $authorize): void
    {
        $this->register(level: $level, authorize: $authorize);
    }

    public function registerParents(string $level, callable $parents): void
    {
        if ($this->declarations->parentsFor($level) !== null || $level === 'platform') {
            throw new LogicException('Parents already registered or unavailable.');
        }
        $this->declarations->registerParents(level: $level, parents: $parents);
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
            $parentResolver = $this->declarations->parentsFor($level);
            $parents = $parentResolver === null ? [] : $parentResolver($id);
            if ($level === 'school' && $parentResolver !== null) {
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
        if (in_array($level, ['school', 'platform'], true) || $this->declarations->checkFor($level) !== null) {
            throw new LogicException('Проверка доступа ступени уже зарегистрирована или принадлежит Platform.');
        }

        $this->declarations->registerScope(level: $level, authorize: $authorize);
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

        $check = $this->declarations->checkFor($level);
        if ($check === null || $check($scopeId, $tenant->schoolId(), $tenant->isPlatform()) !== true) {
            throw new LogicException('Носитель ступени не зарегистрировал доступ к этому контуру.');
        }
    }
}
