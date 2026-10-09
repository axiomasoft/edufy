<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasurePortResult;
use Edufy\Kernel\Lifecycle\ErasureReport;

final readonly class CompletenessReport
{
    /** @var list<string> */
    public array $failedContours;

    /** @var list<string> */
    public array $bypassedContours;

    /**
     * @param  list<string>  $failedContours
     * @param  list<string>  $bypassedContours
     */
    public function __construct(
        public int $retentionContoursSucceeded,
        public int $retentionContoursFailed,
        public int $erasureContoursSucceeded,
        public int $erasureContoursBypassed,
        public int $erasureContoursFailed,
        array $failedContours = [],
        array $bypassedContours = [],
    ) {
        $this->failedContours = $failedContours;
        $this->bypassedContours = $bypassedContours;
    }

    public function isErasureComplete(): bool
    {
        return $this->erasureContoursFailed === 0 && $this->erasureContoursBypassed === 0;
    }

    /**
     * @param  array<string, array{candidates:int,purged:int,skipped:array<string,int>}>  $retentionResults
     * @param  array<string, array{action:string,counts:array<string,int>,retention_basis:?string}>  $erasureReports
     */
    public static function fromResults(
        DataLifecycleRegistry $registry,
        array $retentionResults,
        array $erasureReports,
        ?ErasurePortResult $messengerPort = null,
        ?ErasurePortResult $socialPort = null,
    ): self {
        $retentionPolicies = $registry->policies();
        $retentionSucceeded = 0;
        $retentionFailed = 0;
        foreach ($retentionPolicies as $policy) {
            /** @var class-string<Model> $modelClass */
            $modelClass = $policy->model();
            $table = $modelClass::query()->getModel()->getTable();
            if (isset($retentionResults[$table])) {
                $retentionSucceeded++;
            }
        }
        $retentionFailed = max(0, count(array_unique(array_map(
            static function ($policy): string {
                /** @var class-string<Model> $modelClass */
                $modelClass = $policy->model();

                return $modelClass::query()->getModel()->getTable();
            },
            $retentionPolicies,
        ))) - $retentionSucceeded);

        $failedContours = [];
        $bypassedContours = [];
        $erasureSucceeded = 0;
        $erasureFailed = 0;
        $erasureBypassed = 0;

        foreach ($registry->erasureHandlers() as $contour => $handler) {
            $report = $erasureReports[$contour] ?? null;
            if ($report === null) {
                $erasureFailed++;
                $failedContours[] = $contour;

                continue;
            }

            if ($report['action'] === 'retain' && ($report['counts']['port_not_implemented'] ?? 0) > 0) {
                $erasureBypassed++;
                $bypassedContours[] = $contour;
            } elseif (($report['counts']['port_failed'] ?? 0) > 0) {
                $erasureFailed++;
                $failedContours[] = $contour;
            } else {
                $erasureSucceeded++;
            }
        }

        foreach ([['msg_port', $messengerPort], ['soc_port', $socialPort]] as [$label, $portResult]) {
            if ($portResult === null) {
                continue;
            }
            if (! $portResult->implemented) {
                $erasureBypassed++;
                $bypassedContours[] = $label;
            } elseif (! $portResult->success) {
                $erasureFailed++;
                $failedContours[] = $label;
            }
        }

        return new self(
            retentionContoursSucceeded: $retentionSucceeded,
            retentionContoursFailed: $retentionFailed,
            erasureContoursSucceeded: $erasureSucceeded,
            erasureContoursBypassed: $erasureBypassed,
            erasureContoursFailed: $erasureFailed,
            failedContours: array_values(array_unique($failedContours)),
            bypassedContours: array_values(array_unique($bypassedContours)),
        );
    }

    /**
     * @param  array<string, ErasureReport>  $reports
     * @return array<string, array<string, mixed>>
     */
    public static function erasureReportsToArray(array $reports): array
    {
        $mapped = [];
        foreach ($reports as $contour => $report) {
            $mapped[$contour] = $report->toArray();
        }

        return $mapped;
    }
}
