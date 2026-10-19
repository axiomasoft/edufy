<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Illuminate\Support\Facades\DB;
use LogicException;
use Notifications\Domain\Models\NotificationPartitionStep;

/** DETACH CONCURRENTLY and FINALIZE for notifications partitions, and only as notifications_maintenance. */
final class NotificationPartitionMaintenance
{
    public function purge(CarbonImmutable $at): RetentionResult
    {
        $this->assertMaintenance();
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Partition retention requires no outer transaction.');
        }
        $days = $this->days();
        $result = new RetentionResult;
        $this->capture();
        foreach (NotificationPartitionStep::query()->where('status', '!=', 'dropped')->orderBy('id')->get() as $step) {
            $this->step(step: $step, at: $at, days: $days, result: $result);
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
            if (! preg_match("/^FOR VALUES FROM \('([^']+)'\) TO \('([^']+)'\)$/", (string) $row->bounds, $matches) && ! preg_match("/^FOR VALUES FROM \(\('([^']+)'\)\) TO \(\('([^']+)'\)\)$/", (string) $row->bounds, $matches)) {
                throw new LogicException('Unbounded or unsupported retention partition.');
            }
            NotificationPartitionStep::query()->firstOrCreate(
                ['parent_table' => 'notifications', 'partition_name' => $row->relname, 'relation_oid' => (int) $row->oid],
                ['lower_bound' => CarbonImmutable::parse($matches[1]), 'upper_bound' => CarbonImmutable::parse($matches[2]), 'status' => 'attached'],
            );
        }
    }

    private function step(NotificationPartitionStep $step, CarbonImmutable $at, int $days, RetentionResult $result): void
    {
        $step->refresh();
        $name = $this->identifier($step->partition_name);
        $inherited = $this->inheritance($name);
        if ($step->upper_bound > $at->subDays($days)) {
            if (in_array($step->status, ['detaching', 'detached'], true) && $inherited === null) {
                $this->reattach(name: $name, step: $step);
            }
            if ($inherited !== null && $inherited->inhdetachpending) {
                DB::statement('ALTER TABLE notifications DETACH PARTITION "'.$name.'" FINALIZE');
                $this->reattach(name: $name, step: $step);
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
                if ($this->inheritance($name) === null) {
                    return;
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
        DB::statement('DROP TABLE "'.$name.'"');
        $step->update(['status' => 'dropped']);
        $result->purged++;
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
