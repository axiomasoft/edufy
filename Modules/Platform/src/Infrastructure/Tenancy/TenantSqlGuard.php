<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\TenantContext;
use Platform\Infrastructure\Audit\AuditRepository;
use Platform\Infrastructure\Outbox\DeadLetterStore;
use Platform\Infrastructure\Outbox\InboxDeduplicator;
use Platform\Infrastructure\Outbox\OutboxRelay;
use Platform\Infrastructure\Settings\CachedSettingsRepository;
use Platform\Infrastructure\StateMachine\NamedStateMachine;

/** Raw-доступ к школьным таблицам требует поимённого repository; остальные пути — scoped Eloquent. */
final class TenantSqlGuard
{
    private bool $inspecting = false;

    public function check(string $sql, array $bindings, Connection $connection): void
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql);

        if ($this->inspecting || $connection->pretending() || ! preg_match('/^\s*(select|with|insert|update|delete)\b/i', $sql)) {
            return;
        }

        $connection->reconnectIfMissingConnection();

        preg_match_all('/\b(?:from|join|update|into)\s+(?:only\s+)?(?:"?\w+"?\.)?"?([a-z_][a-z0-9_]*)"?/i', $sql, $matches);

        foreach (array_unique($matches[1]) as $table) {
            // Единственное межшкольное исключение outbox: инфраструктурные операции в явном platform-контексте.
            if ($table === 'domain_event_outbox' && app(TenantContext::class)->isPlatform()) {
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                    // Обработчик/afterCommit callback не наследуют право relay читать все школы.
                    if (($frame['class'] ?? '') === InboxDeduplicator::class && ($frame['function'] ?? '') === 'process') {
                        break;
                    }
                    if (($frame['class'] ?? '') === OutboxRelay::class
                        && in_array($frame['function'] ?? '', ['sweep', 'deliver', 'acknowledge', 'fail', 'failLocked'], true)
                        || ($frame['class'] ?? '') === DeadLetterStore::class
                        && in_array($frame['function'] ?? '', ['replay', 'acknowledge', 'alertOverdue'], true)) {
                        continue 2;
                    }
                }
            }
            $this->inspecting = true;

            try {
                $schoolTable = $connection->getSchemaBuilder()->hasColumn(table: $table, column: 'school_id');
            } finally {
                $this->inspecting = false;
            }

            if ($table === 'set_values') {
                $settingsOwner = false;
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                    $settingsOwner = $settingsOwner || ($frame['class'] ?? '') === CachedSettingsRepository::class;
                }
                if (! $settingsOwner) {
                    $tenant = app(TenantContext::class);
                    if (! preg_match('/^\s*select\b/i', $sql) || ! $tenant->isPlatform()) {
                        throw new LogicException('set_values доступен через SettingsPort; модель допускает только platform-чтение.');
                    }
                    if (! preg_match('/"scope_id" is null/i', $sql)) {
                        throw new LogicException('Platform-чтение set_values требует scope_id IS NULL.');
                    }
                }
            }

            if (! $schoolTable) {
                continue;
            }

            $tenant = app(TenantContext::class);
            $school = $tenant->schoolId();
            $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            $eloquent = false;
            $owner = false;

            foreach ($frames as $frame) {
                $class = $frame['class'] ?? '';
                $method = $frame['function'] ?? '';
                $eloquent = $eloquent || $class === Builder::class || $class === Model::class;
                $owner = $owner || ($class === AuditRepository::class && $method === 'write')
                    || ($class === NamedStateMachine::class && $method === 'writeStatus');
            }

            if (! $eloquent && ! $owner) {
                throw new LogicException('Raw-доступ к школьному носителю вне allowlist запрещён.');
            }

            $isInsert = preg_match('/^\s*insert\b/i', $sql) === 1;

            if (preg_match('/^\s*insert\s+into\s+"?'.preg_quote($table, '/').'"?\s*\((.*?)\)\s*values\s*(.*)$/is', $sql, $insert)) {
                $columns = array_map(fn (string $column): string => trim($column, ' "'), explode(',', $insert[1]));
                $index = array_search('school_id', $columns, true);

                if ($index === false || count($bindings) % count($columns) !== 0) {
                    throw new LogicException('Школьный INSERT требует явный school_id.');
                }

                foreach (array_chunk($bindings, count($columns)) as $row) {
                    $tenant->assertSchool($row[$index]);
                }
            }

            if (! $isInsert) {
                // Поддерживаем однозначный конъюнктивный SQL; каждое вхождение таблицы требует собственного tenant-предиката.
                if (preg_match("/\\b(or|union|with)\\b|--|\\/\\*|'/i", $sql)) {
                    throw new LogicException('Неоднозначный школьный SQL требует отдельного scoped repository.');
                }
                preg_match_all('/\b(?:from|join|update)\s+(?:only\s+)?(?:"?\w+"?\.)?"?'.preg_quote($table, '/').'"?(?:\s+(?:as\s+)?(?!where\b|set\b|on\b|join\b|inner\b|left\b|right\b|order\b|limit\b|for\b)"?([a-z_][a-z0-9_]*)"?)?/i', $sql, $occurrences, PREG_SET_ORDER);
                if ($occurrences === []) {
                    throw new LogicException('Не распознан школьный SQL-носитель.');
                }
                $aliases = [];
                foreach ($occurrences as $occurrence) {
                    $alias = $occurrence[1] ?? $table;
                    if (in_array($alias, $aliases, true)) {
                        throw new LogicException('Каждое вхождение школьного носителя требует уникальный alias.');
                    }
                    $aliases[] = $alias;
                    $predicate = '/"'.preg_quote($alias, '/').'"\."school_id"\s*'.($school === null ? 'is null' : '=\s*\?').'/i';
                    if (! preg_match($predicate, $sql, $match, PREG_OFFSET_CAPTURE)) {
                        throw new LogicException('Каждый школьный SQL-носитель требует tenant-предикат.');
                    }
                    if ($school !== null) {
                        $tenant->assertSchool($bindings[substr_count(substr($sql, 0, $match[0][1]), '?')] ?? null);
                    }
                }
            } elseif (! isset($insert)) {
                throw new LogicException('Школьный INSERT поддерживает только явные VALUES.');
            }

            if (preg_match('/^\s*update\b.*?\bset\b(.*?)(?:\bwhere\b|$)/is', $sql, $update)
                && preg_match('/"?school_id"?\s*=\s*\?/', $update[1], $assignment, PREG_OFFSET_CAPTURE)) {
                $prefix = substr($sql, 0, strpos($sql, $update[1]) + $assignment[0][1]);
                $tenant->assertSchool($bindings[substr_count($prefix, '?')] ?? null);
            }

            if (preg_match('/^\s*(update|delete)/i', $sql) && $table === 'audit_log') {
                throw new LogicException('AuditLog — append-only; raw UPDATE/DELETE запрещены.');
            }
        }
    }
}
