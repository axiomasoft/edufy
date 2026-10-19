<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Illuminate\Support\Facades\DB;
use LogicException;

/** Owner-local required policy snapshot. A platform failure does not invent a value or delete the row. */
final class PolicySnapshot
{
    public const FRESH_SECONDS = 300;

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $floors
     */
    public function remember(string $scopeType, ?string $scopeId, int $version, array $values, array $floors, int $freshSeconds = self::FRESH_SECONDS): void
    {
        $this->assertScope($scopeType, $scopeId);
        $now = now();
        $payload = [
            'version' => $version,
            'values' => json_encode($values, JSON_THROW_ON_ERROR),
            'floors' => json_encode($floors, JSON_THROW_ON_ERROR),
            'fetched_at' => $now,
            'fresh_until' => $now->copy()->addSeconds($freshSeconds),
        ];
        $existing = $this->row($scopeType, $scopeId);
        if ($existing === null) {
            DB::table('carrier_policy_snapshot')->insert($payload + [
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
            ]);

            return;
        }
        DB::table('carrier_policy_snapshot')->where('id', $existing->id)->update($payload);
    }

    public function fresh(string $scopeType, ?string $scopeId): ?object
    {
        $row = $this->row($scopeType, $scopeId);
        if ($row === null) {
            return null;
        }
        if (strtotime((string) $row->fresh_until) < time()) {
            return null;
        }

        return $row;
    }

    public function assertCurrent(string $scopeType, ?string $scopeId, int $version): object
    {
        $this->assertScope($scopeType, $scopeId);
        $row = $this->row($scopeType, $scopeId);
        if ($row === null) {
            throw new LogicException('Требуемый снимок политики отсутствует.');
        }
        if (strtotime((string) $row->fresh_until) < time()) {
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

    private function row(string $scopeType, ?string $scopeId): ?object
    {
        $query = DB::table('carrier_policy_snapshot')->where('scope_type', $scopeType);
        $query = $scopeId === null ? $query->whereNull('scope_id') : $query->where('scope_id', $scopeId);
        $row = $query->first();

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
