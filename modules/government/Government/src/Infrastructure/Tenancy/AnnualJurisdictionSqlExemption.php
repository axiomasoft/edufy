<?php

declare(strict_types=1);

namespace Government\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Government\Domain\Reporting\Jobs\BuildAnnualContingentSnapshotJob;

/** Trusted annual capture/reconciliation may SELECT exact owning carriers across schools, never write them. */
final class AnnualJurisdictionSqlExemption extends OwnerFrameSqlExemption
{
    protected function selectFramePrefixes(): array
    {
        return [];
    }

    public function bypassesSelect(string $table, array $frames): bool
    {
        $methods = match ($table) {
            'org_school_ministry_history' => ['schoolSnapshot'],
            'gov_annual_staging' => ['output'],
            'gov_annual_members' => ['finalize'],
            default => [],
        };
        if ($methods === []) {
            return false;
        }
        foreach ($frames as $frame) {
            if (($frame['class'] ?? null) === BuildAnnualContingentSnapshotJob::class && in_array($frame['function'] ?? null, $methods, true)) {
                return true;
            }
        }

        return false;
    }
}
