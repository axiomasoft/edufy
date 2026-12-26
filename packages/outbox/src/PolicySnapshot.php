<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/** Owner-local required policy snapshot. A platform failure does not invent a value or delete the row. */
final class PolicySnapshot
{
    public const int FRESH_SECONDS = 300;

    /**
     * S1/S2 (settings-invariants): the row covers `keys` (the requested keys and the returned value keys, so a key the
     * Platform answered without a value is known-null, not missing). Under FOR UPDATE: an older version than the stored
     * one is a late reply and changes nothing; the same version merges keysets (one version cannot carry two values for
     * a key, so a differing value is a contract violation); a newer version replaces the row.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $floors
     * @param  list<string>  $keys
     */
    public function remember(string $scopeType, ?string $scopeId, int $version, array $values, array $floors, int $freshSeconds = self::FRESH_SECONDS, array $keys = [], array $strictKeys = []): void
    {
        $this->assertScope($scopeType, $scopeId);
        $covered = array_values(array_unique([...array_map('strval', array_keys($values)), ...$keys]));
        sort($covered);
        DB::transaction(function () use ($scopeType, $scopeId, $version, $values, $floors, $freshSeconds, $covered, $strictKeys): void {
            DB::table('carrier_policy_snapshot')->insertOrIgnore([
                'scope_type' => $scopeType, 'scope_id' => $scopeId, 'version' => 0, 'values' => '{}', 'floors' => '{}',
                'keys' => '[]', 'fetched_at' => now(), 'fresh_until' => now(),
            ]);
            $row = $this->row($scopeType, $scopeId, lock: true) ?? throw new LogicException('Требуемый снимок политики отсутствует.');
            $stored = (int) $row->version;
            if ($version < $stored) {
                return;
            }
            if ($version === $stored) {
                $known = $this->decode($row->values);
                foreach ($values as $key => $value) {
                    if (array_key_exists($key, $known) && $known[$key] !== $value) {
                        Log::warning('settings_snapshot_conflict', ['scope_type' => $scopeType, 'scope_id' => $scopeId, 'version' => $version, 'key' => $key]);
                        throw new LogicException('Снимок политики одной версии содержит разные значения ключа.');
                    }
                }
                $values += $known;
                $floors += $this->decode($row->floors);
                $strictKeys = [...$strictKeys, ...array_map('strval', $this->decode($row->strict_keys))];
                $covered = array_values(array_unique([...$covered, ...array_map('strval', $this->decode($row->keys))]));
                sort($covered);
            }
            $now = now();
            $strict = array_values(array_unique(array_intersect($strictKeys, $covered)));
            sort($strict);
            // A snapshot_changed revision newer than this answer keeps the row stale (remember vs inbox invalidation).
            $staleRevision = $row->stale_revision !== null && (int) $row->stale_revision > $version ? (int) $row->stale_revision : null;
            DB::table('carrier_policy_snapshot')->where('id', $row->id)->update([
                'stale_revision' => $staleRevision,
                'strict_keys' => json_encode($strict, JSON_THROW_ON_ERROR),
                'version' => $version,
                'values' => json_encode((object) $values, JSON_THROW_ON_ERROR),
                'floors' => json_encode((object) $floors, JSON_THROW_ON_ERROR),
                'keys' => json_encode($covered, JSON_THROW_ON_ERROR),
                'fetched_at' => $now,
                'fresh_until' => $now->copy()->addSeconds($freshSeconds),
            ]);
        });
    }

    /**
     * A fresh row that covers every requested key (S1); a key outside the covered keyset is a miss, never a null value.
     *
     * @param  list<string>  $keys
     */
    public function fresh(string $scopeType, ?string $scopeId, array $keys = []): ?object
    {
        $row = $this->row($scopeType, $scopeId);
        if ($row === null || ! $this->isFresh($row)) {
            return null;
        }
        if (array_diff($keys, array_map('strval', $this->decode($row->keys))) !== []) {
            return null;
        }

        return $row;
    }

    /** S4: fresh = before fresh_until and not invalidated by a newer snapshot_changed revision. */
    public function isFresh(object $row): bool
    {
        return now()->lt((string) $row->fresh_until)
            && ($row->stale_revision === null || (int) $row->stale_revision <= (int) $row->version);
    }

    /** The stored row regardless of freshness (last known value for S5/S6). */
    public function lastKnown(string $scopeType, ?string $scopeId): ?object
    {
        $this->assertScope($scopeType, $scopeId);

        return $this->row($scopeType, $scopeId);
    }

    /** @return list<string> */
    public function coveredKeys(object $row): array
    {
        return array_values(array_map('strval', $this->decode($row->keys)));
    }

    /** @return list<string> */
    public function strictKeys(object $row): array
    {
        return array_values(array_map('strval', $this->decode($row->strict_keys)));
    }

    /**
     * S4: platform.settings.snapshot_changed marks every row whose keyset meets changed_keys stale (no hierarchy
     * evaluation: safe over-invalidation). Monotonic, so a duplicate or older event changes nothing.
     *
     * @param  list<string>  $changedKeys
     */
    public function markStale(array $changedKeys, int $revision): int
    {
        if ($changedKeys === []) {
            return 0;
        }

        $literal = '{'.implode(',', array_map(static fn (string $key): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $key).'"', $changedKeys)).'}';

        return DB::table('carrier_policy_snapshot')
            ->whereRaw('jsonb_exists_any(keys, ?::text[])', [$literal])
            ->whereRaw('(stale_revision IS NULL OR stale_revision < ?)', [$revision])
            ->whereRaw('version < ?', [$revision])
            ->update(['stale_revision' => $revision]);
    }

    public function assertCurrent(string $scopeType, ?string $scopeId, int $version): object
    {
        $this->assertScope($scopeType, $scopeId);
        $row = $this->row($scopeType, $scopeId);
        if ($row === null) {
            throw new LogicException('Требуемый снимок политики отсутствует.');
        }
        if (! $this->isFresh($row)) {
            throw new LogicException('Требуемый снимок политики устарел.');
        }
        if ((int) $row->version !== $version) {
            throw new LogicException('Требуемый снимок политики имеет неизвестную версию.');
        }

        return $row;
    }

    public function storedVersion(string $scopeType, ?string $scopeId): int
    {
        return (int) $this->requireRow($scopeType, $scopeId)->version;
    }

    public function assertOverride(string $scopeType, ?string $scopeId, string $key, mixed $value): void
    {
        $row = $this->assertCurrent($scopeType, $scopeId, $this->storedVersion($scopeType, $scopeId));
        $floors = $this->decode($row->floors);
        if (! array_key_exists($key, $floors)) {
            return;
        }
        $floor = $floors[$key];
        if (is_int($floor) || is_float($floor) || (is_string($floor) && is_numeric($floor))) {
            if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
                throw new LogicException('Ослабление обязательного минимума запрещено.');
            }
            if ((float) $value < (float) $floor) {
                throw new LogicException('Ослабление обязательного минимума запрещено.');
            }
        }
    }

    public function putOverride(string $scopeType, ?string $scopeId, string $key, mixed $value): void
    {
        $this->assertOverride($scopeType, $scopeId, $key, $value);
        $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        $query = DB::table('carrier_policy_override')->where('scope_type', $scopeType)->where('setting_key', $key);
        $scopeId === null ? $query->whereNull('scope_id') : $query->where('scope_id', $scopeId);
        if ($query->exists()) {
            $query->update(['value' => $encoded, 'updated_at' => now()]);

            return;
        }
        DB::table('carrier_policy_override')->insert([
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'setting_key' => $key,
            'value' => $encoded,
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    public function values(object $row): array
    {
        $decoded = $this->decode($row->values);

        return is_array($decoded) ? $decoded : [];
    }

    private function requireRow(string $scopeType, ?string $scopeId): object
    {
        return $this->row($scopeType, $scopeId) ?? throw new LogicException('Требуемый снимок политики отсутствует.');
    }

    private function row(string $scopeType, ?string $scopeId, bool $lock = false): ?object
    {
        $query = DB::table('carrier_policy_snapshot')->where('scope_type', $scopeType);
        $query = $scopeId === null ? $query->whereNull('scope_id') : $query->where('scope_id', $scopeId);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        return is_object($row) ? $row : null;
    }

    /** @return array<string, mixed> */
    private function decode(mixed $json): array
    {
        if (is_array($json)) {
            return $json;
        }
        if (! is_string($json) || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function assertScope(string $scopeType, ?string $scopeId): void
    {
        if (! in_array($scopeType, ['school', 'ministry', 'club', 'person', 'platform'], true)) {
            throw new LogicException('Неизвестный тип контура.');
        }
        if ($scopeType === 'platform') {
            if ($scopeId !== null) {
                throw new LogicException('Платформенный контур не имеет идентификатора.');
            }

            return;
        }
        if ($scopeId === null) {
            throw new LogicException('Пустой идентификатор ступени не выбирает платформу.');
        }
    }
}
