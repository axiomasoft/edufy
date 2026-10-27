<?php

declare(strict_types=1);

namespace Platform\Domain\Settings;

use Edufy\Kernel\Settings\LocalSettingsScopeRegistry;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;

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

    /** @internal Durable intents can freeze only ancestry written in the Platform owner database.
     * @param array<string, string> $scopeIds */
    public function assertStoredAncestry(array $scopeIds): void
    {
        foreach (array_keys($scopeIds) as $level) {
            if ($this->declarations->parentsFor($level) !== null) {
                throw new LogicException('Retention intent cannot guard an external ancestry resolver.');
            }
        }
    }

    /** @param array<string, string> $ids
     * @return array<string, string> */
    public function chain(array $ids, TenantContext $tenant): array
    {
        $key = $tenant->key();
        if (array_key_exists('school', $ids) && $ids['school'] === null) {
            throw new LogicException('Пустой идентификатор ступени не выбирает платформу.');
        }
        if (isset($ids['school'])) {
            $this->authorize(level: 'school', scopeId: $ids['school'], tenant: $tenant);
        } elseif ($key->type === 'school') {
            $ids['school'] = (string) $key->id;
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
            $parents = $parentResolver === null ? $this->storedParents(level: $level, id: $id) : $parentResolver($id);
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
        $key = $tenant->key();
        if ($level === 'platform') {
            if (! $key->isPlatform() || $scopeId !== null) {
                throw new LogicException('Платформенная ступень требует явный платформенный контур.');
            }

            return;
        }
        if ($scopeId === null) {
            throw new LogicException('Пустой идентификатор ступени не выбирает платформу.');
        }
        if ($level === 'school') {
            if ($key->type !== 'school' || $key->id !== $scopeId) {
                throw new LogicException('Доступ к другой школе запрещён.');
            }

            return;
        }
        $typed = match ($level) {
            'user' => 'person',
            'ministry' => 'ministry',
            'club' => 'club',
            default => null,
        };
        if ($typed !== null) {
            $tenant->assertKey(new TenantKey($typed, $scopeId));

            return;
        }
        $column = $key->type === 'school' ? $key->id : null;
        $check = $this->declarations->checkFor($level);
        if ($check === null || $check($scopeId, $column, $key->isPlatform()) !== true) {
            throw new LogicException('Носитель ступени не зарегистрировал доступ к этому контуру.');
        }
    }

    /** @return array<string, string> */
    private function storedParents(string $level, string $id): array
    {
        if (! DB::getSchemaBuilder()->hasTable('set_scope_ancestry')) {
            return [];
        }
        $parents = [];
        foreach (DB::table('set_scope_ancestry')->where('child_level', $level)->where('child_id', $id)->get() as $row) {
            $parents[(string) $row->parent_level] = (string) $row->parent_id;
        }

        return $parents;
    }
}
