<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Reconcile;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Contracts\SchoolLifecycleContexts;
use Throwable;

/**
 * C1.1 reconcile job for orphans without CASCADE (A3.1-5, as C5.1 for moderation): the cross-service FKs from school
 * rows to identity accounts are K1 insert/update triggers, so an account that later stops being canonical leaves
 * school rows behind. The job discovers every K1-guarded column of the school schema from the installed triggers,
 * checks each referenced account through the same K1 function and records one finding. It never deletes school
 * rows (DP-08 §2.3 educational history); the disposition of orphans is an owner decision.
 */
final readonly class OrphanReferences
{
    /**
     * Carriers scoped by two schools instead of school_id (their tenant rule requires the exact two-school predicate).
     * A row of such a carrier is visible from both schools and is counted once per school scope.
     */
    /** Related-school children without school_id, reached through their owning row: child => [parent, foreign key]. */
    private const array CHILD_CARRIERS = ['org_school_event_participants' => ['org_school_events', 'event_id']];

    private const array TWO_SCHOOL_CARRIERS = ['idt_student_transfers' => ['from_school_id', 'to_school_id']];

    public function __construct(private TenantContext $tenant, private SchoolLifecycleContexts $contexts, private AuditPort $audit) {}

    /** @return array{checked_accounts: int, orphans: array<string, list<string>>, orphan_rows: int} */
    public function scan(bool $record = true): array
    {
        $columns = $this->guardedColumns();
        /** @var array<string, array<string, true>> $references account => places */
        $references = [];
        $this->eachCarrier($columns, function (string $place, Builder $query, string $column) use (&$references): void {
            foreach ($query->distinct()->pluck($column) as $id) {
                $references[(string) $id][$place] = true;
            }
        });
        /** @var array<string, list<string>> $orphans place => accounts */
        $orphans = [];
        foreach ($references as $id => $places) {
            if (! $this->canonical((string) $id)) {
                foreach (array_keys($places) as $place) {
                    $orphans[$place][] = (string) $id;
                }
            }
        }
        ksort($orphans);
        $rows = 0;
        if ($orphans !== []) {
            $this->eachCarrier(array_intersect_key($columns, $orphans), function (string $place, Builder $query, string $column) use ($orphans, &$rows): void {
                $rows += $query->whereIn($column, $orphans[$place])->count();
            });
        }
        $result = ['checked_accounts' => count($references), 'orphans' => $orphans, 'orphan_rows' => $rows];
        if ($record && $rows > 0) {
            // One platform finding for the whole service (it spans schools); the scheduler runs without a context.
            $this->tenant->runFor(TenantKey::platform(), fn () => $this->audit->write(new AuditRecord(
                action: 'school.reconcile.orphans_found',
                objectType: 'school',
                payload: ['orphan_rows' => $rows, 'columns' => array_map('count', $orphans)],
            )));
        }

        return $result;
    }

    /** @return array<string, array{table: string, column: string, school: bool}> "table.column" => carrier */
    public function guardedColumns(): array
    {
        $columns = [];
        $triggers = DB::select("SELECT c.relname AS tbl, pg_get_triggerdef(t.oid) AS def FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE t.tgname = 'k1_canonical_reference' AND n.nspname = current_schema() ORDER BY c.relname");
        foreach ($triggers as $trigger) {
            $table = (string) $trigger->tbl;
            preg_match('/k1_guard_canonical_reference\((.*)\)/', (string) $trigger->def, $args);
            $school = DB::selectOne('SELECT count(*) AS n FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?', [$table, 'school_id'])->n > 0;
            foreach (array_filter(array_map(static fn (string $arg): string => trim($arg, " '"), explode(',', $args[1] ?? ''))) as $column) {
                if (preg_match('/^[a-z_][a-z0-9_]*$/', $column) === 1 && preg_match('/^[a-z_][a-z0-9_]*$/', $table) === 1) {
                    $columns[$table.'.'.$column] = ['table' => $table, 'column' => $column, 'school' => $school];
                }
            }
        }
        ksort($columns);

        return $columns;
    }

    /**
     * Runs $visit for every guarded column in every context that owns its rows: carriers without a school in the platform
     * context, school carriers in each school with the carrier's own school predicate.
     *
     * @param  array<string, array{table: string, column: string, school: bool}>  $columns
     * @param  callable(string, Builder, string): void  $visit
     */
    private function eachCarrier(array $columns, callable $visit): void
    {
        $this->contexts->forEachContext(function () use ($columns, $visit): void {
            $school = $this->tenant->key()->storedId();
            foreach ($columns as $place => $column) {
                $table = $column['table'];
                $schoolScoped = $column['school'] || isset(self::TWO_SCHOOL_CARRIERS[$table]) || isset(self::CHILD_CARRIERS[$table]);
                if ($schoolScoped !== ($school !== null)) {
                    continue;
                }
                $visit($place, $this->carrierQuery($table, $column['column'], $school), $table.'.'.$column['column']);
            }
        });
    }

    private function carrierQuery(string $table, string $column, ?string $school): Builder
    {
        // A plain Eloquent query (no tenant scope of its own): the school predicate below is the carrier's.
        $model = new class extends Model
        {
            public $timestamps = false;
        };
        $query = $model->setTable($table)->newQuery()->whereNotNull($table.'.'.$column);
        if ($school !== null) {
            $carriers = self::TWO_SCHOOL_CARRIERS[$table] ?? null;
            $parent = self::CHILD_CARRIERS[$table] ?? null;
            match (true) {
                $carriers !== null => $query->where(fn (Builder $scope) => $scope->where($table.'.'.$carriers[0], $school)->orWhere($table.'.'.$carriers[1], $school)),
                $parent !== null => $query->whereIn($table.'.'.$parent[1], fn ($owner) => $owner->select('id')->from($parent[0])->where($parent[0].'.school_id', $school)),
                default => $query->where($table.'.school_id', $school),
            };
        }

        return $query;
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
