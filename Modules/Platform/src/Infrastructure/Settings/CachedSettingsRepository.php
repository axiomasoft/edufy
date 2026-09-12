<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Settings;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Domain\Settings\SettingsValueValidator;
use Throwable;

final readonly class CachedSettingsRepository
{
    public function __construct(
        private Repository $cache,
        private SettingsCacheKey $keys,
        private SettingsValueValidator $validator,
        private TenantContext $tenant,
        private SettingsScopeRegistry $scopes,
    ) {}

    /** @param array<string, string> $scopeIds @return array{found: bool, value: mixed} */
    public function value(string $key, SetScopeLevel $level, ?string $scopeId, array $scopeIds): array
    {
        $scopeKey = $this->keys->scope(key: $key, level: $level->key, scopeId: $scopeId);
        $cacheKey = null;

        // Нельзя публиковать незакоммиченные значения или читать старый кэш внутри транзакции.
        if (DB::transactionLevel() === 0) {
            try {
                $generation = $this->cache->get($scopeKey.':generation', '0');
                $cacheKey = $this->keys->value(scopeKey: $scopeKey, scopeIds: $scopeIds, generation: $generation);
                $cached = $this->cache->get($cacheKey);

                if ($cached !== null) {
                    return $cached;
                }
            } catch (Throwable) {
                $cacheKey = null;
            }
        }

        $row = DB::table('set_values')->where(column: 'definition_key', operator: '=', value: $key)
            ->where(column: 'scope_level', operator: '=', value: $level->key)
            ->where(column: 'scope_type', operator: '=', value: $level->carrier_table)
            ->where(column: 'scope_id', operator: '=', value: $scopeId)->first();
        $result = ['found' => $row !== null, 'value' => $row === null ? null : json_decode($row->value, true, flags: JSON_THROW_ON_ERROR)];

        if ($cacheKey !== null) {
            try {
                $this->cache->put(key: $cacheKey, value: $result, ttl: SettingsCacheKey::TTL);
            } catch (Throwable) {
                // Cache outage: источник истины остаётся БД, старые записи истекут по TTL.
            }
        }

        return $result;
    }

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy): void
    {
        DB::transaction(function () use ($key, $level, $scopeId, $value, $updatedBy): void {
            $definition = SetDefinition::query()->where('key', $key)->where('is_active', true)->lockForUpdate()->firstOrFail();
            $scope = SetScopeLevel::query()->where('key', $level)->where('is_active', true)->firstOrFail();

            if (! in_array('set', $scope->resolvers, true)
                || ($level !== 'platform' && ! in_array($level, $definition->scope_levels, true))
                || (($level === 'platform') !== ($scopeId === null))) {
                throw ValidationException::withMessages([$key => 'Переопределение недоступно на этой ступени.']);
            }

            if ($level === 'platform') {
                $this->tenant->assertSchool(null);
            }

            $this->scopes->authorize(level: $level, scopeId: $scopeId, tenant: $this->tenant);

            if (! $this->tenant->isPlatform() && (in_array($definition->category, ['billing', 'privacy'], true) || isset($definition->constraints['editable_by']))) {
                throw new \LogicException('Привилегированная настройка требует platform-контекст до подключения actor policy.');
            }

            $this->validator->validate(definition: $definition, value: $value);
            $now = now();
            $target = DB::table('set_values')->where('definition_key', $key)->where('scope_type', $scope->carrier_table)->where('scope_id', $scopeId);
            $values = ['scope_level' => $level, 'value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_by' => $updatedBy, 'updated_at' => $now];

            if ($target->exists()) {
                $target->update($values);
            } else {
                DB::table('set_values')->insert($values + ['id' => (string) Str::uuid7(), 'definition_key' => $key, 'scope_type' => $scope->carrier_table, 'scope_id' => $scopeId, 'created_at' => $now]);
            }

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
}
