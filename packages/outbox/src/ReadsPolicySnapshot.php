<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceIdentity;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

/** Consumer side of platform.settings.snapshot. A fresh local row is used without a call. */
trait ReadsPolicySnapshot
{
    public function resolve(string $key, array $scopeIds = []): mixed
    {
        $many = $this->resolveMany([$key], $scopeIds);

        return $many[$key] ?? null;
    }

    public function resolveMany(array $keys, array $scopeIds = []): array
    {
        [$type, $id] = $this->scope($scopeIds);
        $values = $this->snapshotValues($type, $id, array_values(array_map('strval', $keys)));
        $picked = [];
        foreach ($keys as $key) {
            $picked[$key] = $values[$key] ?? null;
        }

        $picked = $this->overridden($type, $id, $picked);
        // Owner-local finer levels below the contour (e.g. a school's class_subject) override last, in order.
        foreach ($scopeIds as $level => $scopeId) {
            if (is_string($level) && ! $this->isContour($level) && is_string($scopeId)) {
                $picked = $this->overridden($this->localLevel($level), $scopeId, $picked);
            }
        }

        // A previously valid local override must still respect the owner's current territorial minimum.
        foreach ($picked as $key => $value) {
            $minimum = $this->snapshotMinimumKeys()[RetentionDayAlias::source($key)] ?? null;
            if ($minimum !== null && is_int($value) && is_int($values[$minimum] ?? null)) {
                $picked[$key] = max($value, $values[$minimum]);
            }
        }

        return $picked;
    }

    /**
     * S1/S4–S6 (settings-invariants), decided before any network call:
     * - a fresh row covering the keys answers locally;
     * - inside a DB transaction there is no pull (S5): a strict key or an uncovered key → CapabilityUnavailable,
     *   otherwise the last known value;
     * - outside a transaction pull K ∪ keys (S1 keeps the row's coverage); if Platform cannot answer, a covered,
     *   non-strict last known value is served and logged, anything else → CapabilityUnavailable (S6, never a default).
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function snapshotValues(string $type, ?string $id, array $keys): array
    {
        $store = app(PolicySnapshot::class);
        $row = $store->lastKnown($type, $id);
        $covered = $row !== null ? $store->coveredKeys($row) : [];
        $uncovered = array_diff($keys, $covered);
        if ($row !== null && $uncovered === [] && $store->isFresh($row)) {
            return $store->values($row);
        }
        $strict = $row !== null ? array_intersect($keys, $store->strictKeys($row)) : [];
        if (DB::transactionLevel() > 0) {
            if ($row === null || $uncovered !== [] || $strict !== []) {
                throw new CapabilityUnavailable('settings', 'platform', 'snapshot_stale_in_transaction');
            }

            return $store->values($row);
        }
        try {
            return $this->pull($type, $id, array_values(array_unique([...$covered, ...$keys])));
        } catch (LogicException $unavailable) {
            if ($row === null || $uncovered !== [] || $strict !== []) {
                throw new CapabilityUnavailable('settings', 'platform', 'snapshot_unavailable');
            }
            Log::warning('settings_snapshot_stale_served', ['scope_type' => $type, 'scope_id' => $id, 'version' => (int) $row->version, 'keys' => $keys]);

            return $store->values($row);
        }
    }

    private function isContour(string $level): bool
    {
        return in_array($level, ['user', 'person', 'school', 'ministry', 'club', 'platform'], true);
    }

    /** An owner-local level below the tenant contour; it never names a platform contour. */
    private function localLevel(string $level): string
    {
        if (preg_match('/^[a-z][a-z_]{0,39}$/', $level) !== 1) {
            throw new LogicException('Неизвестный тип контура.');
        }

        return $level;
    }

    /**
     * An owner-local override written by put() (above the floor, assertOverride) wins over the snapshot value of
     * the same scope; without it put() had no effect on resolve().
     *
     * @param  array<string, mixed>  $picked
     * @return array<string, mixed>
     */
    private function overridden(string $type, ?string $id, array $picked): array
    {
        $sources = [];
        foreach (array_keys($picked) as $key) {
            $sources[$key] = RetentionDayAlias::source($key);
        }
        $query = DB::table('carrier_policy_override')->where('scope_type', $type)->whereIn('setting_key', array_values($sources));
        $id === null ? $query->whereNull('scope_id') : $query->where('scope_id', $id);
        foreach ($query->get(['setting_key', 'value']) as $row) {
            foreach ($sources as $key => $source) {
                if ($source === (string) $row->setting_key) {
                    $picked[$key] = json_decode((string) $row->value, true);
                }
            }
        }

        return $picked;
    }

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        $this->assertWritableKey($key);
        if ($this->isContour($level)) {
            app(PolicySnapshot::class)->putOverride($this->scopeType($level), $scopeId, $key, $value);

            return;
        }
        // A finer owner-local level (class_subject, ...) inside the current tenant; the tenant contour's floor
        // still applies, so a local override cannot weaken a mandatory minimum.
        $level = $this->localLevel($level);
        if ($scopeId === null) {
            throw new LogicException('Неизвестный тип контура.');
        }
        $tenant = app(TenantContext::class)->key();
        $store = app(PolicySnapshot::class);
        $store->assertOverride($tenant->type, $tenant->id, $key, $value);
        $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        $query = DB::table('carrier_policy_override')->where('scope_type', $level)->where('scope_id', $scopeId)->where('setting_key', $key);
        if ($query->exists()) {
            $query->update(['value' => $encoded, 'updated_at' => now()]);

            return;
        }
        DB::table('carrier_policy_override')->insert(['scope_type' => $level, 'scope_id' => $scopeId, 'setting_key' => $key, 'value' => $encoded, 'updated_at' => now()]);
    }

    public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        $this->assertWritableKey($key);
        if (! $this->isContour($level)) {
            DB::table('carrier_policy_override')->where('scope_type', $this->localLevel($level))->where('scope_id', $scopeId)->where('setting_key', $key)->delete();

            return;
        }
        $type = $this->scopeType($level);
        $store = app(PolicySnapshot::class);
        $store->assertCurrent($type, $scopeId, $store->storedVersion($type, $scopeId));
        $query = DB::table('carrier_policy_override')->where('scope_type', $type)->where('setting_key', $key);
        $scopeId === null ? $query->whereNull('scope_id') : $query->where('scope_id', $scopeId);
        $query->delete();
    }

    public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
    {
        return ['key' => $key, 'value' => $this->resolve($key, $scopeIds)];
    }

    public function registerScope(string $level, callable $authorize): void {}

    public function registerParents(string $level, callable $parents): void {}

    /** Owner-local canonical setting => declared minimum key, where the wire values carry that minimum. */
    private function snapshotMinimumKeys(): array
    {
        return [];
    }

    private function assertWritableKey(string $key): void
    {
        if (RetentionDayAlias::source($key) !== $key) {
            throw new LogicException('Retention snapshot aliases are read-only; write the canonical setting.');
        }
    }

    /** @param array<string, string> $scopeIds @return array{0: string, 1: ?string} */
    private function scope(array $scopeIds): array
    {
        foreach (['user' => 'person', 'person' => 'person', 'school' => 'school', 'ministry' => 'ministry', 'club' => 'club', 'platform' => 'platform'] as $level => $type) {
            if (array_key_exists($level, $scopeIds)) {
                return [$type, $scopeIds[$level]];
            }
        }
        $key = app(TenantContext::class)->key();

        return [$key->type, $key->id];
    }

    private function scopeType(string $level): string
    {
        return match ($level) {
            'user', 'person' => 'person',
            'school' => 'school',
            'ministry' => 'ministry',
            'club' => 'club',
            'platform' => 'platform',
            default => throw new LogicException('Неизвестный тип контура.'),
        };
    }

    /** @param list<string> $keys @return array<string, mixed> */
    private function pull(string $scopeType, ?string $scopeId, array $keys): array
    {
        $store = app(PolicySnapshot::class);
        try {
            $result = $this->client()->call('platform.settings.snapshot_v2', [
                'keys' => $keys,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
            ], new CallContext((string) Str::uuid7(), (string) Str::uuid7(), [
                'type' => $scopeType,
                'owner' => 'platform',
                'id' => $scopeId,
                'purpose' => 'settings.snapshot',
            ]));
        } catch (\Throwable) {
            throw new LogicException('Снимок политики недоступен.');
        }
        if (! $result->ok()) {
            throw new LogicException('Снимок политики недоступен.');
        }
        $data = $result->data['result'] ?? null;
        if (! is_array($data) || ! isset($data['version'], $data['values']) || ! is_array($data['values'])) {
            throw new LogicException('Снимок политики недоступен.');
        }
        $floors = [];
        foreach ($data['values'] as $key => $value) {
            if (is_string($key) && str_ends_with($key, '_floor')) {
                $floors[substr($key, 0, -6)] = $value;
                $floors[$key] = $value;
            }
        }
        foreach ($this->snapshotMinimumKeys() as $key => $minimum) {
            if (array_key_exists($minimum, $data['values'])) {
                $floors[$key] = $data['values'][$minimum];
            }
        }
        if (! is_array($data['strict_keys'] ?? null)) {
            throw new LogicException('Снимок политики недоступен.');
        }
        $strict = array_values(array_filter($data['strict_keys'], 'is_string'));
        $store->remember($scopeType, $scopeId, (int) $data['version'], $data['values'], $floors, keys: $keys, strictKeys: $strict);

        return $data['values'];
    }

    private function client(): WireClient
    {
        $catalog = app(ContractCatalog::class);
        $base = (string) config('wire.platform.url', 'http://127.0.0.1');
        $secret = (string) config('wire.platform.secret', 'platform-consumer-secret-32bytes!!');
        $caller = (string) config('wire.platform.caller', app(ServiceIdentity::class)->id);

        return new WireClient($catalog, new OwnerEndpoint($caller, 'platform', $base, $secret, testing: ! app()->environment('production')));
    }
}
