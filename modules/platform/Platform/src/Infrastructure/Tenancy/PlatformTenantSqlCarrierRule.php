<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Edufy\Outbox\DeadLetter;
use Edufy\Outbox\InboxDeduplicator as CarrierInbox;
use Edufy\Outbox\Relay;
use Illuminate\Database\Connection;
use LogicException;
use Platform\Infrastructure\Audit\AuditRepository;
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
            'audit_log' => $this->audit(sql: $sql, frames: $frames, tenant: $tenant),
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
        $relay = ['publishRows', 'acknowledge', 'fail', 'failLocked'];
        $dead = ['replay', 'acknowledge', 'alertOverdue'];
        foreach ($frames as $frame) {
            $class = $frame['class'] ?? '';
            $function = $frame['function'] ?? '';
            if (($class === Relay::class && $function === 'runHandler')
                || (($class === InboxDeduplicator::class || $class === CarrierInbox::class) && $function === 'process')) {
                return false;
            }
            if ((($class === OutboxRelay::class || $class === Relay::class) && in_array($function, $relay, true))
                || (($class === DeadLetterStore::class || $class === DeadLetter::class) && in_array($function, $dead, true))) {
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
        try {
            $tenant->key();
        } catch (LogicException) {
            return false;
        }
        if (preg_match('/^\s*select\b/i', $sql) !== 1 || ! $tenant->isPlatform()) {
            throw new LogicException('set_values доступен через SettingsPort; модель допускает только platform-чтение.');
        }
        if (preg_match('/"scope_id" is null/i', $sql) !== 1) {
            throw new LogicException('Platform-чтение set_values требует scope_id IS NULL.');
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     */
    private function audit(string $sql, array $frames, TenantContext $tenant): bool
    {
        if (preg_match('/^\s*(update|delete)/i', $sql) === 1) {
            throw new LogicException('AuditLog — append-only; raw UPDATE/DELETE запрещены.');
        }
        if ($tenant->key()->type === 'school' || $tenant->key()->isPlatform()) {
            return false;
        }
        foreach ($frames as $frame) {
            if (($frame['class'] ?? '') === AuditRepository::class && ($frame['function'] ?? '') === 'write') {
                return true;
            }
        }

        return false;
    }
}
