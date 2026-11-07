<?php

declare(strict_types=1);

namespace Government\Domain\Reporting;

use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Reporting\Jobs\BuildAnnualContingentSnapshotJob;
use Government\Domain\Reporting\Jobs\DispatchAnnualContingentSnapshot;
use Government\Domain\Reporting\Services\ContingentSnapshotExporter;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Coordinates annual D5 head publication, staged reconciliation, and export preflight verification (H03 / M9).
 */
final readonly class AnnualReportHeadPublication
{
    public function __construct(
        private ?DispatchAnnualContingentSnapshot $dispatcher = null,
        private ?BuildAnnualContingentSnapshotJob $worker = null,
        private ?ContingentSnapshotExporter $exporter = null,
    ) {}

    public function admit(string $requestKey, string $snapshotDate): GovProjectionGeneration
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Annual head publication admission must run outside a SQL transaction.');
        }

        return ($this->dispatcher ?? app(DispatchAnnualContingentSnapshot::class))->dispatch($requestKey, $snapshotDate);
    }

    public function advanceStep(?string $generationId = null): ?int
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Annual head publication worker step must run outside a SQL transaction.');
        }

        return ($this->worker ?? app(BuildAnnualContingentSnapshotJob::class))->workNext($generationId);
    }

    public function runToCompletion(string $requestKey, string $snapshotDate, int $maxSteps = 64): GovProjectionGeneration
    {
        $generation = $this->admit($requestKey, $snapshotDate);
        for ($step = 0; $step < $maxSteps && $generation->refresh()->status !== 'complete'; $step++) {
            if ($this->advanceStep($generation->id) === null) {
                break;
            }
        }
        if ($generation->refresh()->status !== 'complete') {
            throw new LogicException("Annual generation {$generation->id} did not reach complete status within {$maxSteps} steps.");
        }
        // Perform post-publication release step so the producer session is released idempotently.
        $this->advanceStep($generation->id);

        return $generation->refresh();
    }

    public function headGenerationId(string $snapshotDate): ?string
    {
        $value = DB::table('gov_annual_publications')->where('snapshot_date', $snapshotDate)->value('generation_id');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function headRunState(string $snapshotDate): ?array
    {
        $headId = $this->headGenerationId($snapshotDate);
        if ($headId === null) {
            return null;
        }
        $run = DB::table('gov_annual_runs')->where('generation_id', $headId)->first();
        if ($run === null) {
            return null;
        }

        return [
            'generation_id' => $headId,
            'snapshot_date' => (string) $run->snapshot_date,
            'phase' => (string) $run->phase,
            'released' => (bool) $run->released,
            'authority_epoch' => (string) $run->authority_epoch,
            'authority_cursor' => (string) $run->authority_cursor,
            'base_generation_id' => $run->base_generation_id,
            'manifest' => $run->manifest !== null ? json_decode((string) $run->manifest, true, flags: JSON_THROW_ON_ERROR) : null,
            'receipt' => $run->receipt !== null ? json_decode((string) $run->receipt, true, flags: JSON_THROW_ON_ERROR) : null,
        ];
    }

    /**
     * @param  list<string>|null  $basisIds
     * @return list<array<string, mixed>>
     */
    public function exportPublishedRows(string $schoolId, string $officialUserId, string $ministryId, ?array $basisIds = null): array
    {
        return ($this->exporter ?? app(ContingentSnapshotExporter::class))->exportRows($schoolId, $officialUserId, $ministryId, $basisIds);
    }
}
