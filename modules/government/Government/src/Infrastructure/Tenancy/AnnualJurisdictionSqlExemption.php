<?php

declare(strict_types=1);

namespace Government\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Government\Domain\Reporting\Jobs\BuildAnnualContingentSnapshotJob;

/** Government's annual membership capture may SELECT its own dated history across schools, never write it. */
final class AnnualJurisdictionSqlExemption extends OwnerFrameSqlExemption
{
    protected function selectFramePrefixes(): array
    {
        return [];
    }

    public function bypassesSelect(string $table, array $frames): bool
    {
        if ($table !== 'org_school_ministry_history') {
            return false;
        }
        foreach ($frames as $frame) {
            if (($frame['class'] ?? null) === BuildAnnualContingentSnapshotJob::class && ($frame['function'] ?? null) === 'schoolSnapshot') {
                return true;
            }
        }

        return false;
    }
}
