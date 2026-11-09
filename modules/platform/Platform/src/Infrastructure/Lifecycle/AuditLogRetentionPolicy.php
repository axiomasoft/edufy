<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Platform\Application\Lifecycle\ResolveEffectiveRetention;
use Platform\Contracts\AccountRetentionClock;
use Platform\Domain\Models\AuditLog;

final readonly class AuditLogRetentionPolicy implements RetentionPolicy
{
    public function __construct(private PartitionRetentionRepository $partitions, private ResolveEffectiveRetention $retention, private AccountRetentionClock $accounts) {}

    public function model(): string
    {
        return AuditLog::class;
    }

    public function mechanism(): string
    {
        return 'detach-drop';
    }

    public function settingKey(): string
    {
        return 'audit.retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention', 'account_deletion_plus_three_years', 'unknown_subject'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        return $this->partitions->purge(parent: (new AuditLog)->getTable(), at: $at, guard: function (string $partition, CarbonImmutable $upper, CarbonImmutable $at): ?string {
            $days = $this->retention->days(key: $this->settingKey());
            if ($upper > $at->subDays($days)) {
                return 'retention';
            }
            foreach ($this->partitions->accountGroups(partition: $partition) as $row) {
                if ($row->actor_id === null) {
                    return 'unknown_subject';
                }
                $deletedAt = $this->accounts->deletedAt(accountId: $row->actor_id);
                if ($deletedAt === null || $deletedAt > $at->subYears(3)) {
                    return 'account_deletion_plus_three_years';
                }
                if (CarbonImmutable::parse($row->newest) >= $at->subDays($days)) {
                    return 'retention';
                }
            }

            return null;
        });
    }
}
