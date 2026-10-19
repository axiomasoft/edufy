<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Platform\Infrastructure\Lifecycle\PartitionRetentionRepository;
use Platform\Infrastructure\Lifecycle\TombstoneRetentionRunner;

/** Platform retention: the tombstone runner reads its tombstones across schools; the partition retention repository owns a fixed streaming directory and aggregate GROUP BY reads of its partition carriers in the platform context. */
final class PlatformTenantSqlExemption extends OwnerFrameSqlExemption
{
    protected function selectFramePrefixes(): array
    {
        return [
            TombstoneRetentionRunner::class,
        ];
    }

    public function bypassesPlatformRead(string $sql, array $frames): bool
    {
        if (preg_match('/^SELECT .* FROM "[a-z_][a-z0-9_]*" GROUP BY /', $sql) !== 1) {
            return false;
        }
        foreach ($frames as $frame) {
            if (($frame['class'] ?? '') === PartitionRetentionRepository::class && in_array($frame['function'] ?? '', ['groups', 'accountGroups'], true)) {
                return true;
            }
        }

        return false;
    }
}
