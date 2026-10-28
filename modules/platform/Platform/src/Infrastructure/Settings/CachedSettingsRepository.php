<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Settings;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Platform\Application\Settings\SettingsCatalog;
use Platform\Application\Settings\SettingsCatalogCompatibility;
use Platform\Domain\Events\SettingsSnapshotChanged;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;
use Platform\Domain\Settings\SettingsJsonCast;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Domain\Settings\SettingsValueValidator;
use Platform\Infrastructure\Outbox\OutboxWriter;
use Throwable;

final readonly class CachedSettingsRepository implements SettingsCatalogCompatibility
{
    public function __construct(
        private Repository $cache,
        private SettingsCacheKey $keys,
        private SettingsValueValidator $validator,
        private TenantContext $tenant,
        private SettingsScopeRegistry $scopes,
    ) {}

    /**
     * @param  list<string>  $keys
     * @param  iterable<SetScopeLevel>  $levels
     * @param  array<string, string>  $scopeIds
     * @return array<string, array{found: bool, value: mixed, revision: int, schema_version: int|null}>
     */
    public function values(array $keys, iterable $levels, array $scopeIds): array
    {
        $query = DB::table('set_values')->whereIn('definition_key', $keys)->where(function (Builder $query) use ($levels, $scopeIds): void {
            foreach ($levels as $level) {
                if ($level->key === 'platform' || isset($scopeIds[$level->key])) {
                    $query->orWhere(function (Builder $query) use ($level, $scopeIds): void {
                        $query->where('scope_level', $level->key)->where('scope_type', $this->scopeType($level))
                            ->where('scope_id', $level->key === 'platform' ? null : $scopeIds[$level->key]);
                    });
                }
            }
        });
        $values = [];
        foreach ($query->get() as $row) {
            /** @var object{definition_key: string, scope_level: string, value: string, revision: int|string, schema_version: int|string} $row */
            $values[$row->definition_key.':'.$row->scope_level] = ['found' => true, 'value' => SettingsJsonCast::decode(json: $row->value),
                'revision' => (int) $row->revision, 'schema_version' => (int) $row->schema_version];
        }

        return $values;
    }

    /**
     * S3: max(change_seq) of the keys' definitions and of their values/tombstones along the requested scope chain
     * only (platform + the chain's own levels); no other tenant's rows are read.
     *
     * @param  list<string>  $keys
     * @param  iterable<SetScopeLevel>  $levels
     * @param  array<string, string>  $scopeIds
     */
    public function changeSeq(array $keys, iterable $levels, array $scopeIds): int
    {
        if ($keys === []) {
            return 0;
        }
        $pairs = [];
        foreach ($levels as $level) {
            if ($level->key === 'platform' || isset($scopeIds[$level->key])) {
                $pairs[] = [$level->key, $this->scopeType($level), $level->key === 'platform' ? null : $scopeIds[$level->key]];
            }
        }
        $version = (int) DB::table('set_definitions')->whereIn('key', $keys)->max('change_seq');
        foreach (['set_values' => true, 'set_value_tombstones' => false] as $table => $byLevel) {
            $query = DB::table($table)->whereIn('definition_key', $keys)->where(function (Builder $query) use ($pairs, $byLevel): void {
                foreach ($pairs as [$level, $type, $id]) {
                    $query->orWhere(function (Builder $query) use ($level, $type, $id, $byLevel): void {
                        if ($byLevel) {
                            $query->where('scope_level', $level);
                        }
                        $type === null ? $query->whereNull('scope_type') : $query->where('scope_type', $type);
                        $id === null ? $query->whereNull('scope_id') : $query->where('scope_id', $id);
                    });
                }
            });
            $version = max($version, (int) $query->max('change_seq'));
        }

        return $version;
    }

    /** @param list<array<string, mixed>> $entries */
    public function assertCompatible(array $entries): void
    {
        $levels = SetScopeLevel::query()->get()->keyBy('key');
        foreach ($entries as $entry) {
            $definition = new SetDefinition($entry);
            foreach (DB::table('set_values')->where('definition_key', $definition->key)->cursor() as $row) {
                /** @var object{scope_level: string, scope_type: string|null, value: string, schema_version: int|string} $row */
                $scope = $levels->get($row->scope_level);
                if ($scope === null || $this->scopeType($scope) !== $row->scope_type
                    || (int) $row->schema_version !== $definition->schema_version
                    || ($row->scope_level !== 'platform' && ! in_array($row->scope_level, $definition->scope_levels, true))) {
                    throw new LogicException("Settings overrides for {$definition->key} require an explicit migration before catalog sync.");
                }
                $this->validator->validate(definition: $definition, value: SettingsJsonCast::decode(json: $row->value));
            }
        }
    }

    /**
     * @param  array<string, string>  $scopeIds
     * @return array{found: bool, value: mixed, revision: int, schema_version: int|null}
     */
    public function value(string $key, SetScopeLevel $level, ?string $scopeId, array $scopeIds, ?string $catalogHash = null, bool $authoritative = false): array
    {
        $scopeKey = $this->keys->scope(key: $key, level: $level->key, scopeId: $scopeId);
        $cacheKey = null;

        // Нельзя публиковать незакоммиченные значения или читать старый кэш внутри транзакции.
        if (! $authoritative && DB::transactionLevel() === 0) {
            try {
                $generation = $this->cache->get($scopeKey.':generation', '0');
                if (! is_string($generation)) {
                    throw new LogicException('Invalid cache generation.');
                }
                $cacheKey = $this->keys->value(scopeKey: $scopeKey, scopeIds: $scopeIds, generation: $generation);
                $cacheKey .= ':catalog:'.($catalogHash ?? 'module');
                /** @var array{found: bool, value: mixed, revision: int, schema_version: int|null}|null $cached */
                $cached = $this->cache->get($cacheKey);

                if ($cached !== null) {
                    return $cached;
                }
            } catch (Throwable) {
                $cacheKey = null;
            }
        }

        /** @var object{id: string, value: string, revision: int|string, schema_version: int|string}|null $row */
        $row = DB::table('set_values')->where(column: 'definition_key', operator: '=', value: $key)
            ->where(column: 'scope_level', operator: '=', value: $level->key)
            ->where(column: 'scope_type', operator: '=', value: $this->scopeType($level))
            ->where(column: 'scope_id', operator: '=', value: $scopeId)->first();
        $result = ['found' => $row !== null, 'value' => $row === null ? null : SettingsJsonCast::decode(json: $row->value),
            'revision' => $row === null ? 0 : (int) $row->revision, 'schema_version' => $row === null ? null : (int) $row->schema_version];

        if ($cacheKey !== null) {
            try {
                $this->cache->put(key: $cacheKey, value: $result, ttl: SettingsCacheKey::TTL);
            } catch (Throwable) {
                // Cache outage: источник истины остаётся БД, старые записи истекут по TTL.
            }
        }

        return $result;
    }

    public function mutate(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy,
        ?int $expectedRevision, bool $forget, AuditPort $audit, callable $policy): void
    {
        DB::transaction(function () use ($key, $level, $scopeId, $value, $updatedBy, $expectedRevision, $forget, $audit, $policy): void {
            // Serialize sequence allocation through the outer commit. Per-key locks alone let a higher sequence
            // commit first and hide a later lower-sequence change behind the same snapshot max(change_seq).
            // Take this exclusive lock first: never upgrade a shared catalog lock after policy/target/row locks.
            DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['settings-catalog']);
            $definition = app(SettingsCatalog::class)->definition(key: $key);
            // Preserve the policy/target order used by authoritative readers after the catalog writer lock.
            $policyKey = $definition->minimum_key ?? $key;
            $lock = $definition->resolution === 'maximum' || (($definition->constraints['override'] ?? null) === 'tighten_only' && $level === 'platform')
                ? 'pg_advisory_xact_lock' : 'pg_advisory_xact_lock_shared';
            DB::select(query: "SELECT {$lock}(hashtextextended(?, 0))", bindings: ['settings-policy:'.$policyKey]);
            DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ["settings-target:{$key}:{$level}:".($scopeId ?? 'platform')]);
            SetDefinition::query()->where('key', $key)->sharedLock()->firstOrFail();
            $definition = app(SettingsCatalog::class)->definition(key: $key);
            $scope = SetScopeLevel::query()->where('key', $level)->where('is_active', true)->firstOrFail();

            if (! in_array('set', $scope->resolvers, true)
                || ($level !== 'platform' && ! in_array($level, $definition->scope_levels, true))
                || (($level === 'platform') !== ($scopeId === null))) {
                throw ValidationException::withMessages([$key => 'Переопределение недоступно на этой ступени.']);
            }

            if ($level === 'platform') {
                TenantKey::assertColumn($this->tenant, null);
            }

            $this->scopes->authorize(level: $level, scopeId: $scopeId, tenant: $this->tenant);

            if (in_array($level, ['country', 'region'], true) && ! $this->tenant->isPlatform()) {
                throw new LogicException('Territory writes require platform context until actor policies are available.');
            }

            if (! $this->tenant->isPlatform() && (in_array($definition->category, ['billing', 'privacy'], true) || isset($definition->constraints['editable_by']))) {
                throw new LogicException('Привилегированная настройка требует platform-контекст до подключения actor policy.');
            }

            if (! $forget) {
                $this->validator->validate(definition: $definition, value: $value);
                $policy($definition, $value);
            }
            $now = now();
            $target = DB::table('set_values')->where('definition_key', $key)->where('scope_type', $this->scopeType($scope))->where('scope_id', $scopeId);
            /** @var object{id: string, revision: int|string}|null $existing */
            $existing = $target->first();
            if ($expectedRevision !== null && $expectedRevision !== ($existing === null ? 0 : (int) $existing->revision)) {
                throw ValidationException::withMessages([$key => 'Settings revision conflict.']);
            }
            if ($forget && $existing === null) {
                return;
            }
            $id = $existing->id ?? (string) Str::uuid7();
            /** @var object{revision: int|string} $next */
            $next = DB::selectOne("SELECT nextval('set_value_revisions') AS revision");
            $revision = (int) $next->revision;
            $values = ['scope_level' => $level, 'value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_by' => $updatedBy,
                'updated_at' => $now, 'schema_version' => $definition->schema_version, 'revision' => $revision];

            if ($forget) {
                $target->delete();
            } elseif ($existing !== null) {
                $target->update($values);
            } else {
                DB::table('set_values')->insert($values + ['id' => $id, 'definition_key' => $key, 'scope_type' => $this->scopeType($scope), 'scope_id' => $scopeId, 'created_at' => $now]);
            }
            $audit->write(record: new AuditRecord(action: $forget ? 'settings.forgotten' : 'settings.changed', actorId: $updatedBy,
                schoolId: $this->tenant->key()->type === 'school' ? $this->tenant->key()->id : null, objectType: 'set_values', objectId: $id, scopeType: $scope->carrier_table,
                scopeId: $scopeId, payload: ['key' => $key, 'level' => $level, 'previous_revision' => $existing === null ? 0 : (int) $existing->revision,
                    'revision' => $revision, 'schema_version' => $definition->schema_version]));

            // S4: the change notice commits or rolls back with the value (outbox, never HTTP in the transaction).
            app(OutboxWriter::class)->append(new SettingsSnapshotChanged(tenant: $this->tenant, registry: app(EventRegistry::class),
                payload: ['scope_level' => $level, ...($scopeId === null ? [] : ['scope_id' => $scopeId]),
                    'revision' => (int) DB::table($forget ? 'set_value_tombstones' : 'set_values')->where('definition_key', $key)
                        ->where('scope_type', $this->scopeType($scope))->where('scope_id', $scopeId)->value('change_seq'),
                    'changed_keys' => [$key]]));

            $scopeKey = $this->keys->scope(key: $key, level: $level, scopeId: $scopeId);
            // Callback регистрируется внутри той же транзакции, откат его отменяет.
            DB::afterCommit(function () use ($scopeKey): void {
                try {
                    $this->cache->put(key: $scopeKey.':generation', value: (string) Str::uuid7(), ttl: SettingsCacheKey::TTL * 2);
                } catch (Throwable) {
                    // Конечный TTL сохраняет контракт актуальности при отказе cache.
                }
            });
        });
    }

    private function scopeType(SetScopeLevel $level): ?string
    {
        if ($level->key === 'platform') {
            return null;
        }

        return $level->carrier_table ?? $level->key;
    }
}
