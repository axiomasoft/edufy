<?php

declare(strict_types=1);

namespace Edufy\Outbox\Console;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Monthly partitions of the owner-local audit_log (DDL): run with the maintenance credential only —
 * `tools/bin/db maintenance <service> outbox:audit-partitions` (the runtime LOGIN is refused by PostgreSQL).
 */
final class AuditPartitionsCommand extends Command
{
    protected $signature = 'outbox:audit-partitions {--months=3 : months ahead of the current one}';

    protected $description = 'Create the missing monthly partitions of this service\'s audit_log (maintenance credential)';

    public function handle(): int
    {
        $months = max(0, min(24, (int) $this->option('months')));
        $start = new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone('UTC'));
        $created = 0;
        for ($offset = 0; $offset <= $months; $offset++) {
            $from = $start->modify("+{$offset} month");
            $name = 'audit_log_y'.$from->format('Y').'_m'.$from->format('m');
            if (DB::selectOne('select to_regclass(?) as oid', [$name])?->oid !== null) {
                continue;
            }
            DB::statement("CREATE TABLE {$name} PARTITION OF audit_log FOR VALUES FROM ('{$from->format('Y-m-d')}') TO ('{$from->modify('+1 month')->format('Y-m-d')}')");
            $created++;
        }
        $this->info("audit_log partitions created: {$created}");

        return self::SUCCESS;
    }
}
