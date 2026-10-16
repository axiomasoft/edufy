<?php

declare(strict_types=1);

namespace AiCore\Application\Maintenance;

use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

final class EnsureTaskPartitions
{
    public const HORIZON_WEEKS = 4;

    public function execute(?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable(CarbonImmutable::now('UTC')->format('Y-m-d H:i:sP'));
        $table = (new AiTaskPayload)->getTable();
        $weekStart = $now->modify('monday this week')->setTime(0, 0);
        $created = 0;

        OwnerAdmission::require('ai.application.maintenance.ensuretaskpartitions.execute');
        for ($offset = 0; $offset <= self::HORIZON_WEEKS; $offset++) {
            $start = $weekStart->modify("+{$offset} weeks");
            $end = $start->modify('+1 week');
            $partition = $this->partitionName(start: $start);

            if ($this->partitionExists(name: $partition)) {
                continue;
            }

            DB::statement(sprintf(
                "CREATE TABLE %s PARTITION OF %s FOR VALUES FROM ('%s') TO ('%s')",
                $partition,
                $table,
                $start->format('Y-m-d H:i:sP'),
                $end->format('Y-m-d H:i:sP'),
            ));
            $created++;
        }

        return $created;
    }

    public function partitionName(DateTimeImmutable $start): string
    {
        return sprintf('ai_task_payloads_y%s_w%02d', $start->format('o'), (int) $start->format('W'));
    }

    private function partitionExists(string $name): bool
    {
        OwnerAdmission::require('ai.application.maintenance.ensuretaskpartitions.partitionExists');

        // A3.2: only the service's own schema counts (one database, many owner schemas).
        return DB::table('pg_class')
            ->where('relname', $name)
            ->where('relkind', 'r')
            ->where('relnamespace', DB::raw('current_schema()::regnamespace'))
            ->exists();
    }
}
