<?php

declare(strict_types=1);

namespace AiCore\Application\Maintenance;

use AiCore\Infrastructure\Composition\OwnerAdmission;
use AiCore\Infrastructure\Lifecycle\LocalAiPartitionRetention;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class EnsureTaskPartitions
{
    public const HORIZON_WEEKS = 4;

    public function __construct(private LocalAiPartitionRetention $maintenance) {}

    public function execute(?DateTimeImmutable $now = null): int
    {
        OwnerAdmission::require('ai.application.maintenance.ensuretaskpartitions.execute');

        // Existing fixture callers create the horizon inside their test database owner's transaction.
        if (app()->runningUnitTests() && DB::scalar(<<<'SQL'
            SELECT session_user NOT IN ('ai_runtime', 'ai_maintenance') AND pg_get_userbyid(datdba) = session_user
            FROM pg_database WHERE datname = current_database()
            SQL)) {
            return $this->ensureHorizon($now);
        }

        return $this->maintenance->withMaintenanceLock(fn (): int => $this->ensureHorizon($now));
    }

    private function ensureHorizon(?DateTimeImmutable $now): int
    {
        $now = ($now ?? CarbonImmutable::now('UTC'))->setTimezone(new DateTimeZone('UTC'));
        $weekStart = $now->modify('monday this week')->setTime(0, 0);
        $created = 0;

        for ($offset = 0; $offset <= self::HORIZON_WEEKS; $offset++) {
            $start = $weekStart->modify("+{$offset} weeks");
            $partition = $this->partitionName($start);
            if ($this->partitionExists($partition)) {
                continue;
            }

            DB::statement(sprintf(
                'CREATE TABLE IF NOT EXISTS ai."%s" PARTITION OF ai.ai_task_payloads FOR VALUES FROM (\'%s\') TO (\'%s\')',
                $partition, $start->format('Y-m-d H:i:sP'), $start->modify('+1 week')->format('Y-m-d H:i:sP'),
            ));
            $created++;
        }

        return $created;
    }

    public function recoverPendingDetaches(): int
    {
        OwnerAdmission::require('ai.application.maintenance.ensuretaskpartitions.execute');

        return $this->maintenance->recoverPendingDetaches();
    }

    public function partitionName(DateTimeImmutable $start): string
    {
        return sprintf('ai_task_payloads_y%s_w%02d', $start->format('o'), (int) $start->format('W'));
    }

    private function partitionExists(string $name): bool
    {
        OwnerAdmission::require('ai.application.maintenance.ensuretaskpartitions.partitionExists');
        $relation = DB::selectOne(<<<'SQL'
            SELECT i.inhdetachpending
            FROM pg_class c LEFT JOIN pg_inherits i ON i.inhrelid = c.oid AND i.inhparent = 'ai.ai_task_payloads'::regclass
            WHERE c.relnamespace = current_schema()::regnamespace AND c.relname = ?
            SQL, [$name]);
        if ($relation !== null && $relation->inhdetachpending !== false) {
            throw new LogicException("Conflicting or detach-pending AI partition: {$name}.");
        }

        return $relation !== null;
    }
}
