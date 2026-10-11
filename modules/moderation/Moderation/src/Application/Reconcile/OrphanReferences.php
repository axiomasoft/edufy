<?php

declare(strict_types=1);

namespace Moderation\Application\Reconcile;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * C5.1 reconcile job for orphans without CASCADE (A3.1-5): the cross-service FKs from moderation rows to Identity
 * accounts were replaced by K1 insert/update triggers, so an account that later stops being canonical leaves moderation
 * rows behind. The job finds them through the same K1 function and records the finding; it never deletes moderation
 * evidence (DP-08 §2.2 retention) — the disposition of orphans is an owner decision (decisions_needed).
 */
final readonly class OrphanReferences
{
    /** @var array<string, list<string>> table => K1 account columns (as installed by the K1 migration) */
    public const COLUMNS = [
        'mod_appeals' => ['reviewed_by', 'submitted_by'],
        'mod_held_content' => ['resolved_by'],
        'mod_reports' => ['reporter_id', 'resolved_by'],
        'mod_sanctions' => ['issued_by', 'user_id'],
    ];

    public function __construct(
        private TenantContext $tenant,
        private AuditPort $audit,
    ) {}

    /** @return array{checked_accounts: int, orphans: array<string, list<string>>, orphan_rows: int} */
    public function scan(bool $record = true): array
    {

        return $this->tenant->runFor(TenantKey::platform(), function () use ($record): array {
            $accounts = [];
            foreach (self::COLUMNS as $table => $columns) {
                foreach ($columns as $column) {
                    foreach ($this->distinct($table, $column) as $id) {
                        $accounts[$id][] = $table.'.'.$column;
                    }
                }
            }
            $orphans = [];
            $rows = 0;
            foreach ($accounts as $id => $places) {
                if ($this->canonical((string) $id)) {
                    continue;
                }
                foreach ($places as $place) {
                    [$table, $column] = explode('.', $place, 2);
                    $orphans[$place][] = (string) $id;
                    $rows += $this->count($table, $column, (string) $id);
                }
            }
            ksort($orphans);
            $result = ['checked_accounts' => count($accounts), 'orphans' => $orphans, 'orphan_rows' => $rows];
            if ($record && $rows > 0) {
                $this->audit->write(new AuditRecord(
                    action: 'moderation.reconcile.orphans_found',
                    objectType: 'moderation',
                    payload: ['orphan_rows' => $rows, 'columns' => array_map('count', $orphans)],
                ));
            }

            return $result;
        });
    }

    /** @return list<string> */
    private function distinct(string $table, string $column): array
    {
        return array_values(array_map(
            static fn (object $row): string => (string) $row->id,
            DB::select("SELECT DISTINCT {$column}::text AS id FROM {$table} WHERE {$column} IS NOT NULL"),
        ));
    }

    private function count(string $table, string $column, string $id): int
    {
        return (int) DB::selectOne("SELECT count(*) AS n FROM {$table} WHERE {$column} = ?::uuid", [$id])->n;
    }

    private function canonical(string $id): bool
    {
        try {
            DB::transaction(static fn () => DB::select('SELECT identity.assert_canonical_reference_v1(?::uuid)', [$id]));

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
