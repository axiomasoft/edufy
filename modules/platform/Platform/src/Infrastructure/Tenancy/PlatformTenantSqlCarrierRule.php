<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Illuminate\Database\Connection;
use LogicException;
use Platform\Infrastructure\Outbox\DeadLetterStore;
use Platform\Infrastructure\Outbox\InboxDeduplicator;
use Platform\Infrastructure\Outbox\OutboxRelay;
use Platform\Infrastructure\Settings\CachedSettingsRepository;

/** Platform carriers the generic tenant SQL guard cannot decide alone (former inline branches, review A F1). */
final class PlatformTenantSqlCarrierRule implements TenantSqlCarrierRule
{
    public function tables(): array
    {
        return ['domain_event_outbox', 'set_values', 'audit_log'];
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        return match ($table) {
            'domain_event_outbox' => $this->outbox(frames: $frames, tenant: $tenant),
            'set_values' => $this->settings(sql: $sql, frames: $frames, tenant: $tenant),
            'audit_log' => $this->audit(sql: $sql),
            default => false,
        };
    }

    /**
     * The only cross-school outbox exception: relay infrastructure in an explicit platform context. A handler or
     * afterCommit callback under InboxDeduplicator::process does not inherit the relay's right to read all schools.
     *
     * @param  list<array<string, mixed>>  $frames
     */
    private function outbox(array $frames, TenantContext $tenant): bool
    {
        if (! $tenant->isPlatform()) {
            return false;
        }
        foreach ($frames as $frame) {
            $class = $frame['class'] ?? '';
            $function = $frame['function'] ?? '';
            if ($class === InboxDeduplicator::class && $function === 'process') {
                return false;
            }
            if ($class === OutboxRelay::class && in_array($function, ['sweep', 'deliver', 'acknowledge', 'fail', 'failLocked'], true)
                || $class === DeadLetterStore::class && in_array($function, ['replay', 'acknowledge', 'alertOverdue'], true)) {
                return true;
            }
        }

        return false;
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

    private function audit(string $sql): bool
    {
        if (preg_match('/^\s*(update|delete)/i', $sql) === 1) {
            throw new LogicException('AuditLog — append-only; raw UPDATE/DELETE запрещены.');
        }

        return false;
    }
}
