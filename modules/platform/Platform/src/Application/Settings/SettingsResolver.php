<?php

declare(strict_types=1);

namespace Platform\Application\Settings;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Domain\Settings\SettingsValueValidator;
use Platform\Infrastructure\Settings\CachedSettingsRepository;
use Platform\Infrastructure\Settings\SettingsCatalog;

/** Своя реализация по D18/D202; паттерн Platform-портов заимствован из research/03-ecosystem-alignment.md §2. */
final readonly class SettingsResolver implements SettingsPort
{
    public function __construct(
        private CachedSettingsRepository $repository,
        private SettingsValueValidator $validator,
        private TenantContext $tenant,
        private SettingsScopeRegistry $scopes,
        private AuditPort $audit,
    ) {}

    public function resolve(string $key, array $scopeIds = []): mixed
    {
        return $this->explain(key: $key, scopeIds: $scopeIds)['value'];
    }

    /**
     * @param  array<string, string>  $scopeIds
     * @return array<string, mixed>
     */
    public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
    {
        if ($authoritative && DB::transactionLevel() === 0) {
            return DB::transaction(fn (): array => $this->explain(key: $key, scopeIds: $scopeIds, authoritative: true));
        }
        if ($authoritative) {
            DB::select(query: 'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))', bindings: ['settings-catalog']);
        }
        $scopeIds = $this->scopes->chain(ids: $scopeIds, tenant: $this->tenant);
        $definition = app(SettingsCatalog::class)->definition(key: $key);
        if ($authoritative) {
            DB::select(query: 'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))', bindings: ['settings-policy:'.($definition->minimum_key ?? $key)]);
        }
        $levels = SetScopeLevel::query()->where('is_active', true)->whereJsonContains('resolvers', 'set')->orderBy('precedence')->get();

        return $this->evaluate(definition: $definition, scopeIds: $scopeIds, levels: $levels, authoritative: $authoritative);
    }

    /**
     * @param  array<string, string>  $scopeIds
     * @param  Collection<int, SetScopeLevel>  $levels
     * @param  array<string, array{found: bool, value: mixed, revision: int, schema_version: int|null}>|null  $overrides
     * @param  array<string, SetDefinition>|null  $definitions
     * @return array<string, mixed>
     */
    private function evaluate(SetDefinition $definition, array $scopeIds, Collection $levels,
        bool $authoritative, ?array $overrides = null, ?array $definitions = null): array
    {
        $key = $definition->key;
        if ($authoritative) {
            $targets = [];
            foreach ($levels as $level) {
                if ($level->key === 'platform' || (in_array($level->key, $definition->scope_levels, true) && isset($scopeIds[$level->key]))) {
                    $targets[] = 'settings-target:'.$key.':'.$level->key.':'.($level->key === 'platform' ? 'platform' : $scopeIds[$level->key]);
                }
            }
            sort($targets);
            foreach ($targets as $target) {
                DB::select(query: 'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))', bindings: [$target]);
            }
        }
        $this->validator->validate(definition: $definition, value: $definition->default_value);
        $value = $definition->default_value;
        $source = ['level' => 'config', 'scope_id' => null, 'revision' => 0];
        $candidates = [];
        if ($definition->resolution === 'maximum' && array_intersect($definition->scope_levels, ['region', 'country']) !== []
            && isset($scopeIds['school']) && ! isset($scopeIds['country'])) {
            throw new LogicException('A territorial policy requires an explicit school country.');
        }

        foreach ($levels as $level) {
            if ($level->key !== 'platform' && (! in_array($level->key, $definition->scope_levels, true) || ! isset($scopeIds[$level->key]))) {
                continue;
            }

            $scopeId = $level->key === 'platform' ? null : $scopeIds[$level->key];
            if (! ($level->key === 'platform' && ! $this->tenant->isPlatform())) {
                $this->scopes->authorize(level: $level->key, scopeId: $scopeId, tenant: $this->tenant);
            }
            $override = $overrides === null
                ? $this->repository->value(key: $key, level: $level, scopeId: $scopeId, scopeIds: $scopeIds,
                    catalogHash: $definition->catalog_hash, authoritative: $authoritative)
                : ($overrides[$key.':'.$level->key] ?? ['found' => false, 'value' => null, 'revision' => 0, 'schema_version' => null]);

            if ($override['found']) {
                $this->validator->validate(definition: $definition, value: $override['value']);
                if ($override['schema_version'] !== $definition->schema_version) {
                    throw new LogicException('Settings override schema version is stale.');
                }
                $candidate = ['level' => $level->key, 'scope_id' => $scopeId, 'revision' => $override['revision'], 'value' => $override['value']];
                $candidates[] = $candidate;
                if ($definition->resolution === 'maximum') {
                    if ($override['value'] > $value) {
                        $value = $override['value'];
                        $source = $candidate;
                    }
                } else {
                    $value = $override['value'];
                    $source = $candidate;
                    break;
                }
            }
        }

        $raw = $value;
        if (($definition->constraints['override'] ?? null) === 'tighten_only' && ! in_array($source['level'], ['config', 'platform'], true)) {
            $this->validatePlatformPreset(definition: $definition, value: $value, scopeIds: $scopeIds, levels: $levels,
                authoritative: $authoritative, overrides: $overrides);
        }
        $floor = $this->floor(definition: $definition, scopeIds: $scopeIds, authoritative: $authoritative, definitions: $definitions, levels: $levels, overrides: $overrides);
        if ($floor !== null) {
            $value = max($value, $floor['value']);
            $this->validator->validate(definition: $definition, value: $value);
        }

        return ['key' => $key, 'value' => $value, 'raw_value' => $raw, 'source' => $source,
            'floor' => $floor, 'candidates' => $candidates, 'scope_ids' => $scopeIds, 'schema_version' => $definition->schema_version];
    }

    /**
     * @param  array<string, string>  $scopeIds
     * @param  array<string, SetDefinition>|null  $definitions
     * @param  Collection<int, SetScopeLevel>|null  $levels
     * @param  array<string, array{found: bool, value: mixed, revision: int, schema_version: int|null}>|null  $overrides
     * @return array<string, mixed>|null
     */
    private function floor(SetDefinition $definition, array $scopeIds, bool $authoritative, ?array $definitions = null, ?Collection $levels = null, ?array $overrides = null): ?array
    {
        if ($definition->minimum_key === null) {
            return null;
        }
        if ($definitions !== null && $levels === null) {
            throw new LogicException('Batch settings require preloaded scope levels.');
        }
        $minimum = $definitions === null ? app(SettingsCatalog::class)->definition(key: $definition->minimum_key) : $definitions[$definition->minimum_key];
        if ($minimum->minimum_key !== null || $minimum->resolution !== 'maximum' || $minimum->value_type !== 'int'
            || $definition->value_type !== 'int' || array_diff($minimum->scope_levels, ['country', 'region']) !== []) {
            throw new LogicException('Invalid settings minimum relation.');
        }

        return $definitions === null
            ? $this->explain(key: $minimum->key, scopeIds: $scopeIds, authoritative: $authoritative)
            : $this->evaluate(definition: $minimum, scopeIds: $scopeIds, levels: $levels, authoritative: $authoritative, definitions: $definitions, overrides: $overrides);
    }

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        $this->mutate(key: $key, level: $level, scopeId: $scopeId, value: $value, updatedBy: $updatedBy,
            expectedRevision: $expectedRevision, forget: false);
    }

    /**
     * @param  array<string, string>  $scopeIds
     * @param  Collection<int, SetScopeLevel>  $levels
     * @param  array<string, array{found: bool, value: mixed, revision: int, schema_version: int|null}>|null  $overrides
     */
    private function validatePlatformPreset(SetDefinition $definition, mixed $value, array $scopeIds, Collection $levels,
        bool $authoritative, ?array $overrides = null): void
    {
        $platform = $levels->firstWhere('key', 'platform');
        if ($platform === null) {
            throw new LogicException('Platform policy scope is unavailable.');
        }
        $override = $overrides === null
            ? $this->repository->value(key: $definition->key, level: $platform, scopeId: null, scopeIds: $scopeIds,
                catalogHash: $definition->catalog_hash, authoritative: $authoritative)
            : ($overrides[$definition->key.':platform'] ?? ['found' => false, 'value' => null, 'revision' => 0, 'schema_version' => null]);
        $baseline = $override['found'] ? $override['value'] : $definition->default_value;
        $this->validator->validate(definition: $definition, value: $baseline);
        if ($override['found'] && $override['schema_version'] !== $definition->schema_version) {
            throw new LogicException('Platform policy schema version is stale.');
        }
        $this->validator->assertTightening(baseline: $baseline, value: $value, key: $definition->key);
    }

    public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        $this->mutate(key: $key, level: $level, scopeId: $scopeId, value: null, updatedBy: $updatedBy,
            expectedRevision: $expectedRevision, forget: true);
    }

    private function mutate(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy, ?int $expectedRevision, bool $forget): void
    {
        $ids = $scopeId === null ? [] : [$level => $scopeId];
        $ids = $this->scopes->chain(ids: $ids, tenant: $this->tenant);
        $this->repository->mutate(key: $key, level: $level, scopeId: $scopeId, value: $value, updatedBy: $updatedBy,
            expectedRevision: $expectedRevision, forget: $forget, audit: $this->audit,
            policy: function (SetDefinition $definition, mixed $proposed) use ($ids, $level): void {
                if (($definition->constraints['override'] ?? null) === 'tighten_only' && $level !== 'platform') {
                    $levels = SetScopeLevel::query()->where('is_active', true)->whereJsonContains('resolvers', 'set')->get();
                    $this->validatePlatformPreset(definition: $definition, value: $proposed, scopeIds: $ids, levels: $levels, authoritative: true);
                }
                if ($definition->resolution === 'maximum' && ($definition->value_type !== 'int' || $definition->minimum_key !== null
                    || ! in_array($level, ['platform', 'country', 'region'], true))) {
                    throw new LogicException('Minimum policies cannot be set on a school or user.');
                }
                $floor = $this->floor(definition: $definition, scopeIds: $ids, authoritative: true);
                if ($floor !== null && $proposed < $floor['value']) {
                    throw ValidationException::withMessages([$definition->key => 'Value is below the applicable territorial minimum.']);
                }
            });
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $scopeIds
     * @return array{version: int, values: array<string, mixed>, strict_keys: list<string>, missing: list<string>, keyset_hash: string}
     */
    public function snapshot(array $keys, array $scopeIds = []): array
    {
        $keys = array_values(array_unique($keys));
        // #enforcement pair 3 (D-30): values and version come from one REPEATABLE READ snapshot, so a concurrent
        // change cannot yield values of one revision with the version of another. PostgreSQL cannot promote a
        // caller's transaction after it has read data, so reject callers that cannot provide the same guarantee.
        if (DB::transactionLevel() === 0) {
            return DB::transaction(function () use ($keys, $scopeIds): array {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

                return $this->snapshotIn($keys, $scopeIds);
            });
        }

        $isolation = DB::selectOne('SHOW transaction_isolation');
        if (! in_array($isolation->transaction_isolation, ['repeatable read', 'serializable'], true)) {
            throw new LogicException('Settings snapshots require REPEATABLE READ or SERIALIZABLE; read the snapshot before starting a READ COMMITTED transaction.');
        }

        return $this->snapshotIn($keys, $scopeIds);
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $scopeIds
     * @return array{version: int, values: array<string, mixed>, strict_keys: list<string>, missing: list<string>, keyset_hash: string}
     */
    private function snapshotIn(array $keys, array $scopeIds): array
    {
        $values = [];
        $missing = [];
        $sources = [];
        foreach ($keys as $key) {
            $source = $key;
            // Read-only aliases of existing day-valued settings; years/hours and policy floors keep their units.
            if (str_starts_with($key, 'retention.') && str_ends_with($key, '.days')) {
                $candidate = substr($key, strlen('retention.'), -strlen('.days'));
                if (str_ends_with($candidate, '_retention_days') || str_ends_with($candidate, '.retention_days')) {
                    $source = $candidate;
                }
            }
            $sources[$key] = $source;
        }
        $known = SetDefinition::query()->whereIn('key', array_values($sources))->where('is_active', true)
            ->get(['key', 'value_type', 'freshness'])->keyBy('key');
        $resolved = [];
        $strict = [];
        foreach ($keys as $key) {
            $source = $sources[$key];
            $definition = $known->get($source);
            if ($definition !== null && ($key === $source || $definition->value_type === 'int')) {
                // RR supplies a stable view without advisory reader locks. Repository caching is disabled in
                // every open transaction, including this snapshot and an accepted RR/SERIALIZABLE caller.
                if (! array_key_exists($source, $resolved)) {
                    $resolved[$source] = $this->explain(key: $source, scopeIds: $scopeIds);
                }
                $values[$key] = $resolved[$source]['value'];
                // Consumers cover returned keys as well as requested ones: canonical change notices must still
                // invalidate a snapshot requested by alias. No second definition or override namespace is created.
                $values[$source] = $resolved[$source]['value'];
                $requiresFresh = $definition->freshness === 'strict';
                if ($key !== $source && ($floor = $resolved[$source]['floor']) !== null) {
                    $values[$floor['key']] = $floor['value'];
                    if (SetDefinition::query()->where('key', $floor['key'])->where('freshness', 'strict')->exists()) {
                        $strict[] = $floor['key'];
                        $requiresFresh = true;
                    }
                }
                if ($requiresFresh) {
                    $strict[] = $key;
                    $strict[] = $source;
                }
            } else {
                $values[$key] = null;
                $missing[] = $key;
            }
        }

        $strict = array_values(array_unique($strict));
        sort($strict, SORT_STRING);
        $sortedKeys = $keys;
        sort($sortedKeys, SORT_STRING);

        return ['version' => $this->changeSeq(keys: array_values(array_unique($sources)), scopeIds: $scopeIds), 'values' => $values,
            'strict_keys' => $strict, 'missing' => $missing,
            'keyset_hash' => hash('sha256', json_encode($sortedKeys, JSON_THROW_ON_ERROR))];
    }

    /**
     * S3: max(change_seq) of the keys and their floors along the requested scope chain (incl. tombstones), in the
     * explicit tenant context: any change of an effective value raises it; other keys and other tenants do not.
     *
     * @param  list<string>  $keys
     * @param  array<string, string>  $scopeIds
     */
    private function changeSeq(array $keys, array $scopeIds): int
    {
        if ($keys === []) {
            return 0;
        }
        $chain = $this->scopes->chain(ids: $scopeIds, tenant: $this->tenant);
        $floors = SetDefinition::query()->whereIn('key', $keys)->whereNotNull('minimum_key')->pluck('minimum_key')->all();
        $levels = SetScopeLevel::query()->where('is_active', true)->whereJsonContains('resolvers', 'set')->get();

        return $this->repository->changeSeq(keys: array_values(array_unique([...$keys, ...$floors])), levels: $levels, scopeIds: $chain);
    }

    public function resolveMany(array $keys, array $scopeIds = []): array
    {
        if ($keys === []) {
            return [];
        }
        $scopeIds = $this->scopes->chain(ids: $scopeIds, tenant: $this->tenant);
        $definitions = app(SettingsCatalog::class)->definitionsFor(keys: array_values(array_unique($keys)));
        $levels = SetScopeLevel::query()->where('is_active', true)->whereJsonContains('resolvers', 'set')->orderBy('precedence')->get();
        $overrides = $this->repository->values(keys: array_keys($definitions), levels: $levels, scopeIds: $scopeIds);
        $values = [];
        foreach (array_unique($keys) as $key) {
            $values[$key] = $this->evaluate(definition: $definitions[$key], scopeIds: $scopeIds, levels: $levels,
                authoritative: false, definitions: $definitions, overrides: $overrides)['value'];
        }

        return $values;
    }

    public function registerScope(string $level, callable $authorize): void
    {
        $this->scopes->register(level: $level, authorize: $authorize);
    }

    public function registerParents(string $level, callable $parents): void
    {
        $this->scopes->registerParents(level: $level, parents: $parents);
    }
}
