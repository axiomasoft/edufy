<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\DB;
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
        $local = app(PolicySnapshot::class)->fresh($type, $id);
        if ($local !== null) {
            $values = app(PolicySnapshot::class)->values($local);
            $picked = [];
            foreach ($keys as $key) {
                $picked[$key] = $values[$key] ?? null;
            }

            return $picked;
        }
        $remote = $this->pull($type, $id, array_values($keys));
        $picked = [];
        foreach ($keys as $key) {
            $picked[$key] = $remote[$key] ?? null;
        }

        return $picked;
    }

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        $type = $this->scopeType($level);
        app(PolicySnapshot::class)->putOverride($type, $scopeId, $key, $value);
    }

    public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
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
            $result = $this->client()->call('platform.settings.snapshot', [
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
        $store->remember($scopeType, $scopeId, (int) $data['version'], $data['values'], $floors);

        return $data['values'];
    }

    private function client(): WireClient
    {
        $catalog = app(ContractCatalog::class);
        $base = (string) config('wire.platform.url', 'http://127.0.0.1');
        $secret = (string) config('wire.platform.secret', 'platform-consumer-secret-32bytes!!');
        $caller = (string) config('wire.platform.caller', 'school');

        return new WireClient($catalog, new OwnerEndpoint($caller, 'platform', $base, $secret, testing: ! app()->environment('production')));
    }
}
