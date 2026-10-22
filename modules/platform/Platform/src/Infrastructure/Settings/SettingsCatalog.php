<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Settings;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;
use Platform\Domain\Settings\SettingsValueValidator;

/** Config is authoritative; database definitions are a searchable projection. */
/** @phpstan-type Entry array{key: string, category: string, value_type: string, default_value: mixed, constraints: array<string, mixed>|null, scope_levels: list<string>, value_schema: array<string, mixed>, schema_version: int, resolution: string, minimum_key: string|null, freshness?: 'strict'|'eventual'} */
final readonly class SettingsCatalog
{
    public function synchronize(): void
    {
        $entries = $this->definitions();
        $byKey = [];
        /** @var list<string> $levels */
        $levels = SetScopeLevel::query()->whereJsonContains('resolvers', 'set')->pluck('key')->all();
        foreach ($entries as $entry) {
            $this->validateEntry(entry: $entry, levels: $levels);
            if (isset($byKey[$entry['key']])) {
                throw new LogicException('Invalid or duplicate settings catalog entry.');
            }
            if ($entry['resolution'] === 'maximum' && ($entry['value_type'] !== 'int' || ! is_int($entry['default_value']) || $entry['minimum_key'] !== null
                || array_diff($entry['scope_levels'], ['country', 'region']) !== [])) {
                throw new LogicException('Invalid minimum policy definition.');
            }
            app(SettingsValueValidator::class)->validate(definition: new SetDefinition($entry), value: $entry['default_value']);
            $byKey[$entry['key']] = $entry;
        }
        foreach ($entries as $entry) {
            if ($entry['minimum_key'] === null) {
                continue;
            }
            $floor = $byKey[$entry['minimum_key']] ?? null;
            if ($entry['value_type'] !== 'int' || $floor === null || $floor['resolution'] !== 'maximum' || $floor['minimum_key'] !== null) {
                throw new LogicException('Invalid or cyclic settings minimum reference.');
            }
        }
        DB::transaction(function () use ($entries, $byKey): void {
            DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['settings-catalog']);
            app(CachedSettingsRepository::class)->assertCompatible(entries: $entries);
            $known = SetDefinition::query()->pluck('key')->flip()->all();
            foreach ($entries as $entry) {
                $values = $entry;
                // Forward references are completed below; a known target is written at once so an unchanged
                // catalog sync is a no-op for the change_seq triggers (S3).
                // S5: freshness=strict keys are never served stale inside a consumer transaction; absent = eventual.
                $values['freshness'] = $entry['freshness'] ?? 'eventual';
                $values['minimum_key'] = isset($known[$entry['minimum_key'] ?? '']) ? $entry['minimum_key'] : null;
                SetDefinition::query()->updateOrCreate(attributes: ['key' => $entry['key']], values: $values + [
                    'catalog_hash' => self::hash(entry: $entry), 'description' => "Каноническая настройка {$entry['key']}.", 'is_active' => true,
                ]);
            }
            foreach ($entries as $entry) {
                if ($entry['minimum_key'] !== null) {
                    SetDefinition::query()->where('key', $entry['key'])->update(['minimum_key' => $entry['minimum_key']]);
                }
            }
            SetDefinition::query()->whereNotNull('catalog_hash')->whereNotIn('key', array_keys($byKey))->update(['is_active' => false]);
            SetScopeLevel::query()->whereIn('key', ['country', 'region'])->update(['is_active' => true]);
        });
    }

    /** @param array<string, mixed> $entry
     * @param  list<string>  $levels
     */
    private function validateEntry(array $entry, array $levels): void
    {
        if (! is_string($entry['key'] ?? null) || ! is_int($entry['schema_version'] ?? null) || $entry['schema_version'] < 1
            || ! is_array($entry['value_schema'] ?? null) || ! is_array($entry['scope_levels'] ?? null)
            || ! in_array($entry['resolution'] ?? null, ['replace', 'maximum'], true)
            || ! in_array($entry['freshness'] ?? 'eventual', ['strict', 'eventual'], true)) {
            throw new LogicException('Invalid settings catalog entry.');
        }
        foreach ($entry['scope_levels'] as $level) {
            if (! is_string($level) || ! in_array($level, $levels, true)) {
                throw new LogicException('Unknown setting scope level.');
            }
        }
    }

    /**
     * @return list<Entry>
     */
    public function definitions(): array
    {
        /** @var list<Entry> $entries */
        $entries = config('settings.definitions', []);

        return $entries;
    }

    public function definition(string $key): SetDefinition
    {
        $definition = SetDefinition::query()->where('key', $key)->where('is_active', true)->firstOrFail();

        return $this->hydrate(definition: $definition);
    }

    /** @param list<string> $keys
     * @return array<string, SetDefinition>
     */
    public function definitionsFor(array $keys): array
    {
        $definitions = [];
        foreach (SetDefinition::query()->whereIn('key', $keys)->where('is_active', true)->get() as $definition) {
            $definitions[$definition->key] = $this->hydrate(definition: $definition);
        }
        foreach ($keys as $key) {
            if (! isset($definitions[$key])) {
                throw (new ModelNotFoundException)->setModel(SetDefinition::class, [$key]);
            }
        }
        $missing = [];
        foreach ($definitions as $definition) {
            if ($definition->minimum_key !== null && ! isset($definitions[$definition->minimum_key])) {
                $missing[] = $definition->minimum_key;
            }
        }
        if ($missing !== []) {
            foreach (SetDefinition::query()->whereIn('key', $missing)->where('is_active', true)->get() as $definition) {
                $definitions[$definition->key] = $this->hydrate(definition: $definition);
            }
            foreach ($missing as $key) {
                if (! isset($definitions[$key])) {
                    throw new LogicException('Settings minimum definition is unavailable.');
                }
            }
        }

        return $definitions;
    }

    private function hydrate(SetDefinition $definition): SetDefinition
    {
        $key = $definition->key;
        $matched = false;
        foreach ($this->definitions() as $entry) {
            if ($entry['key'] !== $key) {
                continue;
            }
            if ($definition->catalog_hash !== self::hash(entry: $entry)) {
                throw new LogicException("Settings catalog projection is stale for {$key}; run SetDefinitionsSeeder.");
            }
            // Never use an independently edited database default for canonical keys.
            $definition->fill($entry);
            $matched = true;
            break;
        }
        if (! $matched && $definition->catalog_hash !== null) {
            throw new LogicException("Removed canonical settings key {$key} is unavailable.");
        }

        return $definition;
    }

    /** @param Entry $entry */
    public static function hash(array $entry): string
    {
        return hash('sha256', json_encode($entry, JSON_THROW_ON_ERROR));
    }
}
