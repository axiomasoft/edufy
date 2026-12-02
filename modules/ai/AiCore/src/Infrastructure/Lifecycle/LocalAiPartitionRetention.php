<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Application\Maintenance\PartitionMaintenance;
use AiCore\Application\Ports\Platform\PartitionRetentionPort;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Generator;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

final readonly class LocalAiPartitionRetention implements PartitionMaintenance, PartitionRetentionPort
{
    private const JOURNAL = 'ai.ai_partition_maintenance_steps';

    public function __construct(private TenantContext $tenant) {}

    public function purge(string $parent, CarbonImmutable $at, callable $guard): RetentionResult
    {
        if ($parent !== 'ai_task_payloads') {
            throw new LogicException('AI partition retention DDL is only allowed for ai_task_payloads.');
        }

        return $this->withMaintenanceLock(function () use ($at, $guard): RetentionResult {
            DB::transaction(fn () => $this->capture());
            $result = new RetentionResult;
            // PostgreSQL permits only one unfinished detach per parent. Resume it first.
            $steps = DB::table(self::JOURNAL)->where('status', '!=', 'dropped')
                ->orderByRaw('EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid = relation_oid::oid AND inhdetachpending) DESC')
                ->orderBy('id')->get();
            foreach ($steps as $step) {
                $this->journalFailure($step, fn () => $this->purgeStep($step, $at, $guard, $result));
            }

            return $result;
        });
    }

    /** Serialize the owner's ensure, recovery and purge across the autocommit DDL boundaries. */
    public function withMaintenanceLock(callable $operation): mixed
    {
        $login = DB::scalar('SELECT session_user');
        if ($login === 'ai_runtime') {
            throw new LogicException('ai_runtime is refused before partition DDL.');
        }
        if ($login !== 'ai_maintenance') {
            throw new LogicException("AI partition DDL requires session_user ai_maintenance, got '{$login}'.");
        }
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new LogicException('DETACH PARTITION CONCURRENTLY must execute outside a SQL transaction.');
        }
        if (! $this->tenant->isPlatform() || DB::scalar('SELECT current_schema()') !== 'ai') {
            throw new LogicException('AI partition maintenance requires platform context in the ai schema.');
        }

        $previous = DB::scalar('SHOW lock_timeout');
        DB::statement("SET lock_timeout = '3s'");
        try {
            DB::selectOne("SELECT pg_advisory_lock(hashtextextended('ai.ai_task_payloads:maintenance', 0))");
            try {
                return $operation();
            } finally {
                DB::selectOne("SELECT pg_advisory_unlock(hashtextextended('ai.ai_task_payloads:maintenance', 0))");
            }
        } finally {
            DB::selectOne("SELECT pg_catalog.set_config('lock_timeout', ?, false)", [$previous]);
        }
    }

    private function capture(): void
    {
        if (DB::scalar("SELECT pg_get_partkeydef(to_regclass('ai.ai_task_payloads'))") !== 'RANGE (created_at)') {
            throw new LogicException('AI partition retention requires RANGE (created_at).');
        }

        $children = DB::select(<<<'SQL'
            SELECT c.oid, c.relname, n.nspname, pg_get_expr(c.relpartbound, c.oid) AS bounds
            FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE i.inhparent = 'ai.ai_task_payloads'::regclass
            SQL);
        foreach ($children as $child) {
            if ($child->bounds === 'DEFAULT') {
                throw new LogicException('Refusing partition detach while a DEFAULT partition exists.');
            }
            if ($child->nspname !== 'ai' || ! preg_match("/^FOR VALUES FROM \\('([^']+)'\\) TO \\('([^']+)'\\)$/D", $child->bounds, $bounds)) {
                throw new LogicException('Expected a bounded range partition in the ai schema.');
            }
            $this->qualifiedChild($child->relname);
            $active = DB::table(self::JOURNAL)->where('partition_name', $child->relname)->where('status', '!=', 'dropped')->first();
            if ($active !== null) {
                $this->assertOid($active, (int) $child->oid);
                if (! CarbonImmutable::parse($active->lower_bound)->eq($bounds[1]) || ! CarbonImmutable::parse($active->upper_bound)->eq($bounds[2])) {
                    throw new LogicException('Partition bounds differ from the maintenance journal.');
                }
            }
            DB::insert(<<<'SQL'
                INSERT INTO ai.ai_partition_maintenance_steps (parent_table, partition_name, relation_oid, lower_bound, upper_bound)
                VALUES ('ai_task_payloads', ?, ?, ?, ?)
                ON CONFLICT (parent_table, partition_name, relation_oid) DO NOTHING
                SQL, [$child->relname, $child->oid, $bounds[1], $bounds[2]]);
        }
    }

    public function recoverPendingDetaches(): int
    {
        return $this->withMaintenanceLock(function (): int {
            DB::transaction(fn () => $this->capture());
            $finalized = 0;
            foreach (DB::table(self::JOURNAL)->where('status', '!=', 'dropped')->get() as $step) {
                $pending = $this->pending($step);
                if ($pending === true) {
                    $this->assertOid($step, $this->oid($step));
                    $this->journalFailure($step, fn () => $this->detach($step, true));
                    $finalized++;
                } elseif ($pending === null && $step->status === 'detaching' && $step->last_action === 'finalize') {
                    // The previous FINALIZE committed before its journal update.
                    $this->assertDetached($step);
                    $this->markDetached($step, 'finalize');
                }
            }

            return $finalized;
        });
    }

    private function purgeStep(object $step, CarbonImmutable $at, callable $guard, RetentionResult $result): void
    {
        $table = $this->qualifiedChild($step->partition_name);
        $oid = $this->oid($step);
        if ($oid === null) {
            if (! in_array($step->status, ['detaching', 'detached'], true)) {
                throw new LogicException('Attached partition disappeared outside retention.');
            }
            $this->record($step, ['status' => 'dropped', 'last_action' => 'crash_reconciled_dropped', 'dropped_at' => DB::raw('clock_timestamp()')]);

            return;
        }
        $this->assertOid($step, $oid);
        $pending = $this->pending($step);
        if ($pending === null && $step->status === 'attached') {
            throw new LogicException('Partition detached outside retention.');
        }
        $upper = CarbonImmutable::parse($step->upper_bound);
        if ($upper > $at && $pending === false) {
            return;
        }

        $result->candidates++;
        $reason = DB::transaction(function () use ($table, $step, $upper, $at, $guard) {
            DB::statement("LOCK TABLE {$table} IN SHARE MODE");
            $this->assertOid($step, $this->oid($step));

            return $upper > $at ? 'retention' : $guard($step->partition_name, $upper, $at);
        });
        if ($reason !== null && $pending === false) {
            $this->record($step, ['status' => 'attached', 'last_skip_reason' => $reason]);
            $result->skip($reason);

            return;
        }
        if ($reason !== null) {
            $this->record($step, ['last_skip_reason' => $reason]);
        }
        if ($pending !== null) {
            $this->detach($step, $pending);
        } else {
            $this->assertDetached($step);
            if ($step->status !== 'detached') {
                $this->markDetached($step, $step->last_action === 'finalize' ? 'finalize' : 'detached');
            }
        }

        $reason = DB::transaction(function () use ($table, $step, $upper, $at, $guard, $reason): ?string {
            DB::statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
            $this->assertDetached($step);
            $skip = $reason ?? $guard($step->partition_name, $upper, $at);
            if ($skip !== null) {
                $lower = CarbonImmutable::parse($step->lower_bound)->format('Y-m-d H:i:s.uP');
                $end = $upper->format('Y-m-d H:i:s.uP');
                DB::statement("ALTER TABLE ai.ai_task_payloads ATTACH PARTITION {$table} FOR VALUES FROM ('{$lower}') TO ('{$end}')");
                $this->record($step, [
                    'status' => 'attached', 'last_skip_reason' => $skip,
                    'last_action' => $reason === null ? 'reattached_before_drop' : 'reattached_after_guard_skip',
                ]);

                return $skip;
            }
            DB::statement("DROP TABLE {$table}");
            $this->record($step, [
                'status' => 'dropped', 'last_action' => 'dropped', 'last_skip_reason' => null, 'dropped_at' => DB::raw('clock_timestamp()'),
            ]);

            return null;
        });
        if ($reason === null) {
            $result->purged++;
        } else {
            $result->skip($reason);
        }
    }

    private function detach(object $step, bool $pending): void
    {
        $table = $this->qualifiedChild($step->partition_name);
        $this->record($step, ['status' => 'detaching', 'last_action' => $pending ? 'finalize' : 'detach_concurrently']);
        $command = $pending ? 'FINALIZE' : 'CONCURRENTLY';
        DB::statement("ALTER TABLE ai.ai_task_payloads DETACH PARTITION {$table} {$command}");
        $this->markDetached($step, $pending ? 'finalize' : 'detached');
    }

    private function markDetached(object $step, string $action): void
    {
        $this->record($step, ['status' => 'detached', 'last_action' => $action, 'detached_at' => DB::raw('clock_timestamp()')]);
    }

    private function journalFailure(object $step, callable $operation): void
    {
        try {
            $operation();
        } catch (Throwable $error) {
            // The failed transaction has rolled back. Persist the error before propagating it.
            $this->record($step, ['last_error' => $error->getMessage()]);
            throw $error;
        }
    }

    private function record(object $step, array $changes): void
    {
        DB::table(self::JOURNAL)->where('id', $step->id)->update($changes + ['last_error' => null, 'updated_at' => DB::raw('clock_timestamp()')]);
    }

    private function assertDetached(object $step): void
    {
        $this->assertOid($step, $this->oid($step));
        if (DB::scalar('SELECT EXISTS (SELECT FROM pg_inherits WHERE inhrelid = ?::oid)', [$step->relation_oid])) {
            throw new LogicException('Partition is still attached at the DROP boundary.');
        }
    }

    private function assertOid(object $step, ?int $oid): void
    {
        if ($oid !== (int) $step->relation_oid) {
            throw new LogicException('Partition OID mismatch: relation was replaced outside retention.');
        }
    }

    private function oid(object $step): ?int
    {
        $oid = DB::scalar("SELECT oid FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relname = ? AND relkind = 'r'", [$step->partition_name]);

        return $oid === null ? null : (int) $oid;
    }

    /** null means detached; false means normally attached. */
    private function pending(object $step): ?bool
    {
        return DB::scalar("SELECT inhdetachpending FROM pg_inherits WHERE inhparent = 'ai.ai_task_payloads'::regclass AND inhrelid = ?::oid", [$step->relation_oid]);
    }

    private function qualifiedChild(string $name): string
    {
        if (! preg_match('/^[a-z_][a-z0-9_]*$/D', $name) || strlen($name) > 63 || $name === 'ai_task_payloads') {
            throw new LogicException('Unsafe AI partition identifier.');
        }

        return 'ai."'.$name.'"';
    }

    public function groups(string $partition): Generator
    {
        throw new CapabilityUnavailable('ai.platform.partition_retention_port.groups', 'platform', 'pending:ai.platform.partition_retention_port.groups');
    }

    public function accountGroups(string $partition): Generator
    {
        throw new CapabilityUnavailable('ai.platform.partition_retention_port.accountGroups', 'platform', 'pending:ai.platform.partition_retention_port.accountGroups');
    }
}
