<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptionRegistry;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Infrastructure\Outbox\DeadLetterStore;
use Platform\Infrastructure\Outbox\InboxDeduplicator;
use Platform\Infrastructure\Outbox\OutboxRelay;
use Platform\Infrastructure\Settings\CachedSettingsRepository;
use Platform\Infrastructure\StateMachine\NamedStateMachine;

/** Raw-доступ к школьным таблицам требует поимённого repository; остальные пути — scoped Eloquent. */
final class TenantSqlGuard
{
    private bool $inspecting = false;

    public function __construct(
        private readonly TenantSchoolColumnMetadataCache $schoolColumnCache,
        private readonly TenantSqlWriteOwnerRegistry $writeOwners,
        private readonly TenantSqlOwnerExemptionRegistry $ownerExemptions,
    ) {}

    /** @param list<mixed> $bindings */
    public function check(string $sql, array $bindings, Connection $connection): void
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;
        if ($this->ownerExemptions->bypassesStatement(sql: $sql)) {
            return;
        }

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
                    if (($frame['class'] ?? '') === InboxDeduplicator::class && ($frame['function']) === 'process') {
                        break;
                    }
                    if (($frame['class'] ?? '') === OutboxRelay::class
                        && in_array($frame['function'], ['sweep', 'deliver', 'acknowledge', 'fail', 'failLocked'], true)
                        || ($frame['class'] ?? '') === DeadLetterStore::class
                        && in_array($frame['function'], ['replay', 'acknowledge', 'alertOverdue'], true)) {
                        continue 2;
                    }
                }
            }
            // Retention owns a fixed streaming directory and aggregate reads of its partition carriers.
            if (app(TenantContext::class)->isPlatform()) {
                $platformFrames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
                if ($this->ownerExemptions->bypassesPlatformRead(sql: $sql, frames: $platformFrames)) {
                    continue;
                }
                foreach ($platformFrames as $frame) {
                    if (($frame['class'] ?? '') === 'Platform\\Infrastructure\\Lifecycle\\PartitionRetentionRepository'
                        && in_array($frame['function'], ['groups', 'accountGroups'], true)
                        && preg_match('/^SELECT .* FROM "[a-z_][a-z0-9_]*" GROUP BY /', $sql)) {
                        continue 2;
                    }
                }
            }
            $this->inspecting = true;

            try {
                $schoolTable = $this->schoolColumnCache->hasSchoolColumn(connection: $connection, table: $table);
            } finally {
                $this->inspecting = false;
            }

            if ($table === 'set_values') {
                $settingsOwner = false;
                $settingsDetector = false;
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                    $class = $frame['class'] ?? '';
                    $settingsOwner = $settingsOwner || $class === CachedSettingsRepository::class;
                    $settingsDetector = $settingsDetector || str_starts_with($class, 'Clubs\\Domain\\Detectors\\')
                        || str_starts_with($class, 'AiCore\\Infrastructure\\Detectors\\')
                        || str_starts_with($class, 'Messenger\\Infrastructure\\Detectors\\')
                        || str_starts_with($class, 'Social\\Infrastructure\\Detectors\\')
                        || str_starts_with($class, 'Notifications\\Infrastructure\\Detectors\\');
                }
                if ($settingsDetector || $this->ownerExemptions->bypassesSelect(table: $table, frames: debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))) {
                    continue;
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

            // Operational invariant detectors are read-only, platform-owned audits.
            // They deliberately inspect all schools to return violating rows, not a
            // tenant-filtered green boolean; no write capability is delegated.
            if ($table === 'pub_sites' && app(TenantContext::class)->isPlatform() && preg_match('/^\s*select\b/i', $sql)) {
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                    if (($frame['class'] ?? '') === 'Showcase\\Application\\Sites\\PublicSiteReader'
                        && $frame['function'] === 'findPublishedBySlug'
                        && preg_match('/"slug"\s*=\s*\?/i', $sql)
                        && preg_match('/"is_published"\s*=/i', $sql)) {
                        continue 2;
                    }
                }
            }

            if (preg_match('/^\s*select\b/i', $sql)) {
                $selectFrames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
                if ($this->ownerExemptions->bypassesSelect(table: $table, frames: $selectFrames)) {
                    continue;
                }
                foreach ($selectFrames as $frame) {
                    if (str_starts_with($frame['class'] ?? '', 'Clubs\\Domain\\Detectors\\')
                        || str_starts_with($frame['class'] ?? '', 'AiCore\\Infrastructure\\Detectors\\')
                        || str_starts_with($frame['class'] ?? '', 'Billing\\Infrastructure\\Detectors\\')
                        || str_starts_with($frame['class'] ?? '', 'ContentStudio\\Infrastructure\\Detectors\\')
                        || str_starts_with($frame['class'] ?? '', 'Messenger\\Infrastructure\\Detectors\\')
                        || str_starts_with($frame['class'] ?? '', 'Social\\Infrastructure\\Detectors\\')
                        || str_starts_with($frame['class'] ?? '', 'Notifications\\Infrastructure\\Detectors\\')
                        || str_starts_with($frame['class'] ?? '', 'Platform\\Infrastructure\\Lifecycle\\TombstoneRetentionRunner')
                        || str_starts_with($frame['class'] ?? '', 'Messenger\\Infrastructure\\Lifecycle\\MessengerRetentionHoldReader')
                        || str_starts_with($frame['class'] ?? '', 'Moderation\\Infrastructure\\Lifecycle\\ModerationRetentionHoldReader')) {
                        continue 2;
                    }
                }
            }

            if ($table === 'idt_student_transfers') {
                $this->checkTransfer(sql: $sql, bindings: $bindings);

                continue;
            }

            if (! $schoolTable) {
                if (in_array($table, ['org_school_event_participants'], true)) {
                    $tenant = app(TenantContext::class);
                    if ($tenant->schoolId() === null) {
                        throw new LogicException('Related-school SQL requires a school.');
                    }
                    if (! preg_match('/^\s*insert/i', $sql)) {
                        if (preg_match("/\b(or|union|with)\b|'/i", $sql)) {
                            throw new LogicException('Ambiguous related-school SQL requires an owning repository.');
                        }
                        preg_match_all('/\b(?:from|join|update)\s+"?'.preg_quote($table, '/').'"?\b/i', $sql, $relatedOccurrences);
                        if (count($relatedOccurrences[0]) !== 1) {
                            throw new LogicException('Related-school SQL requires one scoped occurrence per carrier.');
                        }
                    }
                    $modelWrite = false;
                    $relatedBuilder = false;
                    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                        $relatedBuilder = $relatedBuilder || ($frame['class'] ?? '') === Builder::class;
                        $modelWrite = $modelWrite || ($frame['class'] ?? '') === Model::class && in_array($frame['function'], ['performInsert', 'performUpdate', 'performDeleteOnModel'], true);
                    }
                    $childFilter = '/"org_school_event_participants"\."event_id" in \(select "id" from "org_school_events"/i';
                    if (! $relatedBuilder && ! $modelWrite || (! $modelWrite && ! preg_match('/^\s*insert/i', $sql) && ! preg_match($childFilter, $sql))) {
                        throw new LogicException('Raw related-school access outside scoped models is forbidden.');
                    }

                }

                continue;
            }

            // FSM-20 may reuse only its own applicant's approved fact from a
            // different school. The reader owns the fixed, non-mutating query;
            // no general cross-school model access is granted.
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                // D246: fixed, locked ID-only club reuse; never delegates arbitrary SQL.
                if (($frame['class'] ?? '') === 'Clubs\\Infrastructure\\Vetting\\ApprovedClubVerificationReader'
                    && $frame['function'] === 'forApplicantOutsideClub'
                    && $sql === 'SELECT v.id, v.club_staff_id, s.user_id, s.club_id, v.status FROM org_club_staff_verifications AS v JOIN org_club_staff AS s ON s.id = v.club_staff_id WHERE s.user_id = ? AND s.club_id <> ? AND v.status = ? ORDER BY v.id LIMIT 1 FOR UPDATE OF v'
                    && count($bindings) === 3 && $bindings[2] === 'approved'
                    && in_array($table, ['org_club_staff_verifications', 'org_club_staff'], true)) {
                    continue 2;
                }
                if (($frame['class'] ?? '') === 'Moderation\\Infrastructure\\Ports\\ActiveTeachingSanctionLookup'
                    && $frame['function'] === 'hasBlockingSanction'
                    && $table === 'mod_sanctions') {
                    continue 2;
                }
            }

            if ($this->ownerExemptions->bypassesSchoolCarrier(
                sql: $sql,
                bindings: $bindings,
                table: $table,
                frames: debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
                connection: $connection,
            )) {
                continue;
            }

            $tenant = app(TenantContext::class);
            $school = $tenant->schoolId();
            $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            $eloquent = false;
            $owner = false;

            foreach ($frames as $frame) {
                $class = $frame['class'] ?? '';
                $method = $frame['function'];
                $eloquent = $eloquent || $class === Builder::class || $class === Model::class;
                $owner = $owner || $this->writeOwners->allowsFrame(class: $class !== '' ? $class : null, method: $method);
            }

            if (! $eloquent && ! $owner) {
                throw new LogicException('Raw-доступ к школьному носителю вне allowlist запрещён.');
            }

            $isInsert = preg_match('/^\s*insert\b/i', $sql) === 1;

            $insertMatched = preg_match('/^\s*insert\s+into\s+"?'.preg_quote($table, '/').'"?\s*\((.*?)\)\s*values\s*(.*)$/is', $sql, $insert) === 1;
            if ($insertMatched) {
                $columns = array_map(fn (string $column): string => trim($column, ' "'), explode(',', $insert[1]));
                $index = array_search('school_id', $columns, true);

                if ($index === false || count($bindings) % count($columns) !== 0) {
                    throw new LogicException('Школьный INSERT требует явный school_id.');
                }

                foreach (array_chunk($bindings, count($columns)) as $row) {
                    $this->assertSchoolBinding($tenant, $row[$index]);
                }
            }

            if (! $isInsert) {
                // Поддерживаем однозначный конъюнктивный SQL; каждое вхождение таблицы требует собственного tenant-предиката.
                $nullableSchoolScopeTables = [
                    'org_clubs', 'org_club_staff', 'org_club_members', 'org_club_schedules', 'org_club_sessions', 'org_club_attendance', 'org_club_staff_verifications',
                    'ai_tasks', 'ai_lesson_summaries', 'ai_recommendations', 'ai_sessions',
                    'mod_sanctions', 'mod_held_content', 'mod_reports',
                    'jrn_parent_digest',
                    'msg_channel_meta', 'msg_moderation_records', 'msg_policies',
                    'soc_post_meta',
                ];
                $hasAllowedNullableSchoolScope = $school !== null && in_array($table, $nullableSchoolScopeTables, true)
                    && preg_match('/\("?'.preg_quote($table, '/').'"?\."?school_id"?\s*=\s*\?\s+or\s+"?'.preg_quote($table, '/').'"?\."?school_id"?\s+is\s+null\)/i', $sql);

                if (! $hasAllowedNullableSchoolScope && preg_match("/\\b(or|union|with)\\b|--|\\/\\*|'/i", $sql)) {
                    throw new LogicException('Неоднозначный школьный SQL требует отдельного scoped repository.');
                }
                preg_match_all('/\b(?:from|join|update)\s+(?:only\s+)?(?:"?\w+"?\.)?"?'.preg_quote($table, '/').'"?(?![a-z0-9_])(?:\s+(?:as\s+)?(?!where\b|set\b|on\b|join\b|inner\b|left\b|right\b|order\b|limit\b|for\b)"?([a-z_][a-z0-9_]*)"?)?/i', $sql, $occurrences, PREG_SET_ORDER);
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
                        $this->assertSchoolBinding($tenant, $bindings[substr_count(substr($sql, 0, $match[0][1]), '?')] ?? null);
                    }
                }
            } elseif (! $insertMatched) {
                throw new LogicException('Школьный INSERT поддерживает только явные VALUES.');
            }

            if (preg_match('/^\s*update\b.*?\bset\b(.*?)(?:\bwhere\b|$)/is', $sql, $update)
                && preg_match('/"?school_id"?\s*=\s*\?/', $update[1], $assignment, PREG_OFFSET_CAPTURE)) {
                $prefix = substr($sql, 0, strpos($sql, $update[1]) + $assignment[0][1]);
                $this->assertSchoolBinding($tenant, $bindings[substr_count($prefix, '?')] ?? null);
            }

            if (preg_match('/^\s*(update|delete)/i', $sql) && $table === 'audit_log') {
                throw new LogicException('AuditLog — append-only; raw UPDATE/DELETE запрещены.');
            }
        }
    }

    /** @param list<mixed> $bindings */
    private function checkTransfer(string $sql, array $bindings): void
    {
        $tenant = app(TenantContext::class);
        $school = $tenant->schoolId();
        if ($school === null) {
            throw new LogicException('Transfer SQL requires an explicit school.');
        }
        $eloquent = false;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $eloquent = $eloquent || in_array($frame['class'] ?? '', [Builder::class, Model::class], true)
                || (($frame['class'] ?? '') === NamedStateMachine::class && in_array($frame['function'], ['writeStatus', 'writeState'], true));
        }
        if (! $eloquent) {
            throw new LogicException('Raw transfer access is forbidden.');
        }
        if (preg_match('/^\s*insert/i', $sql)) {
            if (! preg_match('/^insert into "idt_student_transfers" \((.*?)\) values (.*)$/is', $sql, $insert)) {
                throw new LogicException('Transfer insert requires bound VALUES.');
            }
            $columns = array_map(fn (string $column): string => trim($column, ' "'), explode(',', $insert[1]));
            $from = array_search('from_school_id', $columns, true);
            $to = array_search('to_school_id', $columns, true);
            foreach (array_chunk($bindings, count($columns)) as $row) {
                if (($from === false || ($row[$from] ?? null) !== $school) && ($to === false || ($row[$to] ?? null) !== $school)) {
                    throw new LogicException('Transfer insert is outside both schools.');
                }
            }

            return;
        }
        $pattern = '/\("idt_student_transfers"\."from_school_id" = \? or "idt_student_transfers"\."to_school_id" = \?\)/i';
        if (preg_match_all($pattern, $sql, $predicates, PREG_OFFSET_CAPTURE) !== 1) {
            throw new LogicException('Transfer requires its exact two-school scope.');
        }
        $remaining = preg_replace($pattern, '', $sql);
        if ($remaining === null) {
            throw new LogicException('Transfer SQL could not be normalized.');
        }
        preg_match_all('/\b(?:from|join|update)\s+"?idt_student_transfers"?/i', $sql, $occurrences);
        if (count($occurrences[0]) !== 1 || preg_match("/\b(or|union|with)\b|'/i", $remaining)) {
            throw new LogicException('Ambiguous transfer SQL is forbidden.');
        }
        $offset = $predicates[0][0][1];
        $binding = substr_count(substr($sql, 0, $offset), '?');
        $this->assertSchoolBinding($tenant, $bindings[$binding] ?? null);
        $this->assertSchoolBinding($tenant, $bindings[$binding + 1] ?? null);
    }

    private function assertSchoolBinding(TenantContext $tenant, mixed $schoolId): void
    {
        if ($schoolId !== null && ! is_string($schoolId)) {
            throw new LogicException('School binding must be a string or null.');
        }

        $tenant->assertSchool($schoolId);
    }
}
