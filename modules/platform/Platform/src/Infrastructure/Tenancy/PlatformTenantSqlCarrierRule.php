<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Illuminate\Database\Connection;
use LogicException;
use Platform\Infrastructure\Settings\CachedSettingsRepository;

/**
 * Platform carriers the generic tenant SQL guard cannot decide alone (former inline branches, review A F1).
 * B1.1: domain_event_outbox / audit_log moved to the owner-local chassis rule Edufy\Outbox\Tenancy\OutboxTenantSqlCarrierRule.
 */
final class PlatformTenantSqlCarrierRule implements TenantSqlCarrierRule
{
    public function tables(): array
    {
        return ['set_values'];
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        return $table === 'set_values' && $this->settings(sql: $sql, frames: $frames, tenant: $tenant);
    }

    /**
     * set_values is reached through SettingsPort (CachedSettingsRepository); the model allows only platform reads of
     * global values. Afterwards the generic school rules apply.
     *
     * @param  list<array<string, mixed>>  $frames
     */
    private function settings(string $sql, array $frames, TenantContext $tenant): bool
    {
        foreach ($frames as $frame) {
            if (($frame['class'] ?? '') === CachedSettingsRepository::class) {
                return false;
            }
        }
        if (preg_match('/^\s*select\b/i', $sql) !== 1 || ! $tenant->isPlatform()) {
            throw new LogicException('set_values доступен через SettingsPort; модель допускает только platform-чтение.');
        }
        if (preg_match('/"scope_id" is null/i', $sql) !== 1) {
            throw new LogicException('Platform-чтение set_values требует scope_id IS NULL.');
        }

        return false;
    }
}
