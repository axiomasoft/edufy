<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\PartitionRetentionPort;
use Platform\Domain\Models\RetentionPartitionStep;

/** Owns only catalog-proven RANGE(created_at) children and persisted recovery OIDs. */
final readonly class PartitionRetentionRepository implements PartitionRetentionPort
{
    public function __construct(private TenantContext $tenant) {}

    /** @param callable(string,CarbonImmutable,CarbonImmutable):?string $guard */
    public function purge(string $parent, CarbonImmutable $at, callable $guard): RetentionResult
    {
        if ($parent !== 'audit_log') {
            throw new LogicException('Platform retention DDL is only for audit_log.');
        }
        $session = DB::selectOne('SELECT session_user AS session_user');
        $login = is_object($session) ? (string) $session->session_user : '';
        if ($login === 'platform_runtime') {
            throw new LogicException('platform_runtime is refused before DDL');
        }
        if ($login !== 'platform_maintenance') {
            throw new LogicException('Partition DDL requires session_user platform_maintenance.');
        }
        if (! $this->tenant->isPlatform() || DB::transactionLevel() !== 0) {
            throw new LogicException('Partition retention requires platform context outside a transaction.');
        }
        $parent = $this->identifier($parent);
        $result = new RetentionResult;
        $connection = DB::connection();
        /** @var object{lock_timeout:string} $timeout */
        $timeout = $connection->selectOne('SHOW lock_timeout');
        $oldTimeout = $timeout->lock_timeout;
        $connection->statement("SET lock_timeout = '3s'");
        try {
            $this->capture(parent: $parent);
            foreach (RetentionPartitionStep::query()->where('parent_table', $parent)->where('status', '!=', 'dropped')->orderBy('id')->lazyById(100) as $step) {
                // Bound must be wholly expired; the guard verifies actual rows and current policy.
                if ($step->upper_bound > $at) {
                    continue;
                }
                $name = $this->identifier($step->partition_name);
                $key = "partition-retention:{$parent}:{$name}";
                /** @var object{locked:bool} $row */
                $row = $connection->selectOne(query: 'SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS locked', bindings: [$key]);
                $locked = $row->locked;
                if (! $locked) {
                    $result->skip('busy');

                    continue;
                }
                try {
                    $this->purgeStep(parent: $parent, step: $step, at: $at, guard: $guard, result: $result);
                } finally {
                    $connection->select(query: 'SELECT pg_advisory_unlock(hashtextextended(?, 0))', bindings: [$key]);
                }
            }
        } finally {
            $connection->select(query: "SELECT set_config('lock_timeout', ?, false)", bindings: [$oldTimeout]);
        }

        return $result;
    }

    /** @param callable(string,CarbonImmutable,CarbonImmutable):?string $guard */
    private function purgeStep(string $parent, RetentionPartitionStep $step, CarbonImmutable $at, callable $guard, RetentionResult $result): void
    {
        $step->refresh();
        if ($step->status === 'dropped') {
            return;
        }
        $name = $this->identifier($step->partition_name);
        $relation = $this->relation(name: $name);
        if ($relation === null) {
            // Crash after DROP but before journal update is safe to finish only for a detached journal.
            if (! in_array($step->status, ['detaching', 'detached'], true)) {
                throw new LogicException('An attached partition disappeared outside retention.');
            }
            $step->update(['status' => 'dropped']);

            return;
        }
        if ((int) $relation->oid !== $step->relation_oid) {
            throw new LogicException('Partition was replaced: recovery OID mismatch.');
        }
        $result->candidates++;
        $reason = DB::transaction(callback: function () use ($name, $step, $at, $guard): ?string {
            DB::statement('LOCK TABLE "'.$name.'" IN SHARE MODE');

            return $guard($name, $step->upper_bound, $at);
        });
        if ($reason !== null) {
            $inherited = $this->inheritance(parent: $parent, name: $name);
            if ($inherited?->inhdetachpending) {
                DB::statement('ALTER TABLE "'.$parent.'" DETACH PARTITION "'.$name.'" FINALIZE');
                $inherited = null;
            }
            if ($inherited === null) {
                DB::transaction(callback: function () use ($parent, $name, $step): void {
                    DB::statement('LOCK TABLE "'.$name.'" IN ACCESS EXCLUSIVE MODE');
                    $this->reattach(parent: $parent, name: $name, step: $step);
                });
            }
            $result->skip(reason: $reason);

            return;
        }
        $inherited = $this->inheritance(parent: $parent, name: $name);
        $step->update(['status' => 'detaching']);
        if ($inherited !== null) {
            /** @var object{present:bool} $defaultRow */
            $defaultRow = DB::selectOne(query: "SELECT EXISTS(SELECT 1 FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE i.inhparent = to_regclass(?) AND pg_get_expr(c.relpartbound, c.oid) = 'DEFAULT') AS present", bindings: [$parent]);
            $default = $defaultRow->present;
            if ($default && ! $inherited->inhdetachpending) {
                $reason = DB::transaction(callback: function () use ($parent, $name, $step, $at, $guard): ?string {
                    DB::statement('LOCK TABLE "'.$parent.'" IN ACCESS EXCLUSIVE MODE');
                    DB::statement('LOCK TABLE "'.$name.'" IN ACCESS EXCLUSIVE MODE');
                    $relation = $this->relation(name: $name);
                    if ($relation === null || (int) $relation->oid !== $step->relation_oid || $this->inheritance(parent: $parent, name: $name) === null) {
                        throw new LogicException('Unsafe DEFAULT partition identity at DROP boundary.');
                    }
                    $reason = $guard($name, $step->upper_bound, $at);
                    if ($reason !== null) {
                        $step->update(['status' => 'attached']);

                        return $reason;
                    }
                    DB::statement('ALTER TABLE "'.$parent.'" DETACH PARTITION "'.$name.'"');
                    DB::statement('DROP TABLE "'.$name.'"');
                    $step->update(['status' => 'dropped']);

                    return null;
                });
                if ($reason === null) {
                    $result->purged++;
                } else {
                    $result->skip(reason: $reason);
                }

                return;
            }
            if ($inherited->inhdetachpending) {
                DB::statement('ALTER TABLE "'.$parent.'" DETACH PARTITION "'.$name.'" FINALIZE');
            } else {
                DB::statement('ALTER TABLE "'.$parent.'" DETACH PARTITION "'.$name.'"'.' CONCURRENTLY');
            }
        }
        $step->update(['status' => 'detached']);
        // The lock excludes late direct writes; current settings/account clocks stay locked until DROP commits.
        $reason = DB::transaction(callback: function () use ($parent, $name, $step, $at, $guard): ?string {
            DB::statement('LOCK TABLE "'.$name.'" IN ACCESS EXCLUSIVE MODE');
            $relation = $this->relation(name: $name);
            if ($relation === null || (int) $relation->oid !== $step->relation_oid || $this->inheritance(parent: $parent, name: $name) !== null) {
                throw new LogicException('Unsafe partition identity or attachment at DROP boundary.');
            }
            $reason = $guard($name, $step->upper_bound, $at);
            if ($reason !== null) {
                $this->reattach(parent: $parent, name: $name, step: $step);
                $step->update(['status' => 'attached']);

                return $reason;
            }
            DB::statement('DROP TABLE "'.$name.'"');
            $step->update(['status' => 'dropped']);

            return null;
        });
        if ($reason === null) {
            $result->purged++;
        } else {
            $result->skip(reason: $reason);
        }
    }

    private function reattach(string $parent, string $name, RetentionPartitionStep $step): void
    {
        DB::statement(sprintf('ALTER TABLE "%s" ATTACH PARTITION "%s" FOR VALUES FROM (\'%s\') TO (\'%s\')', $parent, $name, $step->lower_bound->format('Y-m-d H:i:sP'), $step->upper_bound->format('Y-m-d H:i:sP')));
        $step->update(['status' => 'attached']);
    }

    private function capture(string $parent): void
    {
        /** @var object{key:string|null} $keyRow */
        $keyRow = DB::selectOne(query: 'SELECT pg_get_partkeydef(to_regclass(?)) AS key', bindings: [$parent]);
        $key = $keyRow->key;
        if ($key !== 'RANGE (created_at)') {
            throw new LogicException('Retention requires RANGE(created_at).');
        }
        foreach (DB::cursor(query: 'SELECT c.oid, c.relname, pg_get_expr(c.relpartbound, c.oid) AS bounds FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE i.inhparent = to_regclass(?) AND n.nspname = current_schema() ORDER BY c.oid', bindings: [$parent]) as $row) {
            /** @var object{bounds:string,oid:int,relname:string} $row */
            if ($row->bounds === 'DEFAULT') {
                continue;
            }
            if (! preg_match("/^FOR VALUES FROM \(\('([^']+)'\)\) TO \(\('([^']+)'\)\)$/", $row->bounds, $matches)) {
                // PostgreSQL renders scalar timestamptz bounds without the nested parentheses.
                if (! preg_match("/^FOR VALUES FROM \('([^']+)'\) TO \('([^']+)'\)$/", $row->bounds, $matches)) {
                    throw new LogicException('Unbounded or unsupported retention partition.');
                }
            }
            RetentionPartitionStep::query()->firstOrCreate(attributes: ['parent_table' => $parent, 'partition_name' => $row->relname, 'relation_oid' => (int) $row->oid], values: ['lower_bound' => CarbonImmutable::parse($matches[1]), 'upper_bound' => CarbonImmutable::parse($matches[2]), 'status' => 'attached']);
        }
    }

    /** @return object{oid:int}|null */
    private function relation(string $name): ?object
    {
        /** @var object{oid:int}|null $row */
        $row = DB::selectOne(query: 'SELECT oid FROM pg_class WHERE oid = to_regclass(?)', bindings: [$name]);

        return $row;
    }

    /** @return object{inhdetachpending:bool}|null */
    private function inheritance(string $parent, string $name): ?object
    {
        /** @var object{inhdetachpending:bool}|null $row */
        $row = DB::selectOne(query: 'SELECT inhdetachpending FROM pg_inherits WHERE inhparent = to_regclass(?) AND inhrelid = to_regclass(?)', bindings: [$parent, $name]);

        return $row;
    }

    /** @return \Generator<int,object{school_id:string|null,category:string,newest:string}> */
    public function groups(string $partition): \Generator
    {
        $partition = $this->identifier($partition);
        foreach (DB::cursor('SELECT school_id, category, max(created_at) AS newest FROM "'.$partition.'" GROUP BY school_id, category ORDER BY school_id, category') as $row) {
            /** @var object{school_id:string|null,category:string,newest:string} $row */
            yield $row;
        }
    }

    /** @return \Generator<int,object{actor_id:string|null,newest:string}> */
    public function accountGroups(string $partition): \Generator
    {
        $partition = $this->identifier($partition);
        foreach (DB::cursor('SELECT actor_id, max(created_at) AS newest FROM "'.$partition.'" GROUP BY actor_id ORDER BY actor_id') as $row) {
            /** @var object{actor_id:string|null,newest:string} $row */
            yield $row;
        }
    }

    private function identifier(string $name): string
    {
        if (! preg_match('/^[a-z_][a-z0-9_]*$/D', $name)) {
            throw new LogicException('Unsafe retention SQL identifier.');
        }

        return $name;
    }
}
