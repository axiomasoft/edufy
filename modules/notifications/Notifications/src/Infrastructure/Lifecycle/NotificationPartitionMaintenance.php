<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;
use Notifications\Domain\Models\NotificationPartitionStep;

/**
 * Local DDL recovery, only as notifications_maintenance in platform context.
 * Lifecycle admission must remain closed until RetentionDays::during can hold authoritative
 * effective-retention/crisis-floor policy locks through DROP and every tenant can be validated.
 * Catalog identity checks do not make the legacy platform-only cutoff a policy authorization.
 */
final class NotificationPartitionMaintenance
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function purge(CarbonImmutable $at): RetentionResult
    {
        $this->assertMaintenance();
        if (! $this->tenant->isPlatform()) {
            throw new LogicException('Partition retention requires platform context.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Partition retention requires no outer transaction.');
        }
        $days = $this->days();
        $result = new RetentionResult;
        $timeout = DB::selectOne('SHOW lock_timeout')->lock_timeout;
        DB::statement("SET lock_timeout = '3s'");
        try {
            $this->capture();
            foreach (NotificationPartitionStep::query()->where('parent_table', 'notifications')->where('status', '!=', 'dropped')->orderBy('id')->lazyById(100) as $step) {
                $key = 'partition-retention:notifications:'.$step->partition_name;
                $locked = DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS locked', [$key])->locked;
                if (! $locked) {
                    $result->skip('busy');

                    continue;
                }
                try {
                    $this->step(step: $step, at: $at, days: $days, result: $result);
                } finally {
                    DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
                }
            }
        } finally {
            DB::select("SELECT set_config('lock_timeout', ?, false)", [$timeout]);
        }

        return $result;
    }

    private function assertMaintenance(): void
    {
        $row = DB::selectOne('SELECT session_user AS session_user');
        $login = is_object($row) ? (string) $row->session_user : '';
        if ($login === 'notifications_runtime') {
            throw new LogicException('notifications_runtime is refused before DDL');
        }
        if ($login !== 'notifications_maintenance') {
            throw new LogicException('Partition DDL requires session_user notifications_maintenance.');
        }
        if (DB::selectOne('SELECT current_schema() AS schema')->schema !== 'notifications') {
            throw new LogicException('Partition retention requires the notifications schema.');
        }
    }

    private function days(): int
    {
        $row = DB::table('carrier_policy_override')->where('scope_type', 'platform')->whereNull('scope_id')->where('setting_key', 'ntf.retention_days')->first();
        if ($row === null) {
            return 365;
        }
        $decoded = json_decode((string) $row->value, true);

        return is_int($decoded) ? $decoded : 365;
    }

    private function capture(): void
    {
        $key = DB::selectOne("SELECT pg_get_partkeydef(to_regclass('notifications')) AS key");
        if (! is_object($key) || $key->key !== 'RANGE (created_at)') {
            throw new LogicException('Retention requires RANGE(created_at).');
        }
        foreach (DB::cursor("SELECT c.oid, c.relname, pg_get_expr(c.relpartbound, c.oid) AS bounds FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE i.inhparent = to_regclass('notifications') AND n.nspname = current_schema() ORDER BY c.oid") as $row) {
            if ($row->bounds === 'DEFAULT') {
                continue;
            }
            [$lower, $upper] = $this->bounds((string) $row->bounds);
            NotificationPartitionStep::query()->firstOrCreate(
                ['parent_table' => 'notifications', 'partition_name' => $row->relname, 'relation_oid' => (int) $row->oid],
                ['lower_bound' => $lower, 'upper_bound' => $upper, 'status' => 'attached'],
            );
        }
    }

    private function step(NotificationPartitionStep $step, CarbonImmutable $at, int $days, RetentionResult $result): void
    {
        $step->refresh();
        if ($step->status === 'dropped') {
            return;
        }
        $name = $this->identifier($step->partition_name);
        $this->assertIdentity($step);
        $inherited = $this->inheritance($name);
        if ($step->upper_bound > $at->subDays($days)) {
            if (in_array($step->status, ['detaching', 'detached'], true) && $inherited === null) {
                $this->recover($name, $step);
            }
            if ($inherited !== null && $inherited->inhdetachpending) {
                DB::statement('ALTER TABLE notifications DETACH PARTITION "'.$name.'" FINALIZE');
                $this->recover($name, $step);
            }

            return;
        }
        $result->candidates++;
        $step->update(['status' => 'detaching']);
        $inherited = $this->inheritance($name);
        if ($inherited !== null && ! $inherited->inhdetachpending && $this->hasDefault()) {
            DB::transaction(function () use ($name, $step): void {
                DB::statement('LOCK TABLE notifications IN ACCESS EXCLUSIVE MODE');
                DB::statement('LOCK TABLE "'.$name.'" IN ACCESS EXCLUSIVE MODE');
                $this->assertIdentity($step);
                if ($this->inheritance($name) === null) {
                    throw new LogicException('Partition attachment changed before DROP.');
                }
                DB::statement('ALTER TABLE notifications DETACH PARTITION "'.$name.'"');
                DB::statement('DROP TABLE "'.$name.'"');
                $step->update(['status' => 'dropped']);
            });
            if ($step->refresh()->status === 'dropped') {
                $result->purged++;
            }

            return;
        }
        if ($inherited !== null) {
            if ($inherited->inhdetachpending) {
                DB::statement('ALTER TABLE notifications DETACH PARTITION "'.$name.'" FINALIZE');
            } else {
                DB::statement('ALTER TABLE notifications DETACH PARTITION "'.$name.'" CONCURRENTLY');
            }
        }
        if ($this->inheritance($name) !== null) {
            throw new LogicException('Partition detach did not finish.');
        }
        DB::transaction(function () use ($name, $step): void {
            DB::statement('LOCK TABLE "'.$name.'" IN ACCESS EXCLUSIVE MODE');
            $this->assertIdentity($step);
            if ($this->inheritance($name) !== null) {
                throw new LogicException('Partition attachment changed before DROP.');
            }
            DB::statement('DROP TABLE "'.$name.'"');
            $step->update(['status' => 'dropped']);
        });
        $result->purged++;
    }

    private function recover(string $name, NotificationPartitionStep $step): void
    {
        DB::transaction(function () use ($name, $step): void {
            DB::statement('LOCK TABLE "'.$name.'" IN ACCESS EXCLUSIVE MODE');
            $this->assertIdentity($step);
            $this->reattach(name: $name, step: $step);
        });
    }

    /** The journal is recovery authority only for the same local relation, never a replacement or another parent's child. */
    private function assertIdentity(NotificationPartitionStep $step): void
    {
        $name = $this->identifier($step->partition_name);
        $row = DB::selectOne(<<<'SQL'
SELECT c.oid, c.relkind, i.inhparent, pg_get_expr(c.relpartbound, c.oid) AS bounds
FROM pg_class c
JOIN pg_namespace n ON n.oid = c.relnamespace
LEFT JOIN pg_inherits i ON i.inhrelid = c.oid
WHERE c.relname = ? AND n.nspname = 'notifications'
SQL, [$name]);
        if ($step->parent_table !== 'notifications' || $row === null || (int) $row->oid !== $step->relation_oid || $row->relkind !== 'r') {
            throw new LogicException('Unsafe notification partition identity: missing relation, replacement OID or unsupported relation.');
        }
        if ($row->inhparent === null) {
            if (! in_array($step->status, ['detaching', 'detached'], true)) {
                throw new LogicException('An attached notification partition lost its parent.');
            }

            return;
        }
        $parent = DB::selectOne("SELECT 'notifications.notifications'::regclass::oid AS oid");
        if ((int) $row->inhparent !== (int) $parent->oid) {
            throw new LogicException('Notification partition belongs to another parent.');
        }
        [$lower, $upper] = $this->bounds((string) $row->bounds);
        if (! $lower->equalTo($step->lower_bound) || ! $upper->equalTo($step->upper_bound)) {
            throw new LogicException('Notification partition bounds differ from the recovery journal.');
        }
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function bounds(string $bounds): array
    {
        if (! preg_match("/^FOR VALUES FROM \('([^']+)'\) TO \('([^']+)'\)$/", $bounds, $matches) && ! preg_match("/^FOR VALUES FROM \(\('([^']+)'\)\) TO \(\('([^']+)'\)\)$/", $bounds, $matches)) {
            throw new LogicException('Unbounded or unsupported retention partition.');
        }

        return [CarbonImmutable::parse($matches[1]), CarbonImmutable::parse($matches[2])];
    }

    private function reattach(string $name, NotificationPartitionStep $step): void
    {
        DB::statement(sprintf(
            'ALTER TABLE notifications ATTACH PARTITION "%s" FOR VALUES FROM (\'%s\') TO (\'%s\')',
            $name,
            $step->lower_bound->format('Y-m-d H:i:sP'),
            $step->upper_bound->format('Y-m-d H:i:sP'),
        ));
        $step->update(['status' => 'attached']);
    }

    private function hasDefault(): bool
    {
        $row = DB::selectOne("SELECT EXISTS(SELECT 1 FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE i.inhparent = to_regclass('notifications') AND pg_get_expr(c.relpartbound, c.oid) = 'DEFAULT') AS present");

        return is_object($row) && (bool) $row->present;
    }

    /** @return object{inhdetachpending: bool}|null */
    private function inheritance(string $name): ?object
    {
        /** @var object{inhdetachpending: bool}|null $row */
        $row = DB::selectOne("SELECT inhdetachpending FROM pg_inherits WHERE inhparent = to_regclass('notifications') AND inhrelid = to_regclass(?)", [$name]);

        return $row;
    }

    private function identifier(string $name): string
    {
        if (! preg_match('/^[a-z_][a-z0-9_]*$/D', $name)) {
            throw new LogicException('Unsafe retention SQL identifier.');
        }

        return $name;
    }
}
