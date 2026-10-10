<?php

declare(strict_types=1);

namespace Edufy\Outbox\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Edufy\Outbox\DeadLetterStore;
use Edufy\Outbox\InboxDeduplicator;
use Edufy\Outbox\OutboxReader;
use Edufy\Outbox\OutboxRelay;
use Edufy\Outbox\OwnerAuditLog;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Tenant SQL rules of the owner-local carriers (B1.1, moved from PlatformTenantSqlCarrierRule; registered in every
 * service with a schema). domain_event_outbox: the only cross-school access is the relay/dead-letter/reader
 * infrastructure in an explicit platform context — a handler under InboxDeduplicator::process does not inherit it.
 * audit_log: append-only; a platform-context lookup by key is OwnerAuditLog::find.
 */
final class OutboxTenantSqlCarrierRule implements TenantSqlCarrierRule
{
    private const INFRASTRUCTURE = [
        OutboxRelay::class => ['sweep', 'deliver', 'acknowledge', 'fail', 'failLocked', 'markAppended'],
        DeadLetterStore::class => ['replay', 'acknowledge', 'alertOverdue'],
        OutboxReader::class => ['payloadsByName'],
    ];

    public function tables(): array
    {
        return ['domain_event_outbox', 'audit_log'];
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        return match ($table) {
            'domain_event_outbox' => $this->outbox(frames: $frames, tenant: $tenant),
            'audit_log' => $this->audit(sql: $sql, frames: $frames, tenant: $tenant),
            default => false,
        };
    }

    /** @param list<array<string, mixed>> $frames */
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
            if (in_array($function, self::INFRASTRUCTURE[$class] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $frames */
    private function audit(string $sql, array $frames, TenantContext $tenant): bool
    {
        if (preg_match('/^\s*(update|delete)/i', $sql) === 1) {
            throw new LogicException('AuditLog — append-only; raw UPDATE/DELETE запрещены.');
        }
        if ($tenant->isPlatform() && preg_match('/^\s*select\b/i', $sql) === 1) {
            foreach ($frames as $frame) {
                if (($frame['class'] ?? '') === OwnerAuditLog::class && ($frame['function'] ?? '') === 'find') {
                    return true;
                }
            }
        }

        return false;
    }
}
