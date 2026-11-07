<?php

declare(strict_types=1);

namespace Government\Tests\Fixtures;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Reporting\AnnualReportProof;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Domain\Reporting\Jobs\BuildAnnualContingentSnapshotJob;
use Government\Domain\Reporting\Jobs\DispatchAnnualContingentSnapshot;
use Illuminate\Support\Facades\DB;

/** EXPLICIT SYNTHETIC complete evidence. No live producer, authority, policy, history or closure qualification. */
final class SyntheticAnnualSource implements AnnualReportSource
{
    public bool $available = true;

    public array $overrides = [];

    public array $calls = [];

    public function __construct(public array $rows = [], public ?\Closure $observe = null) {}

    public static function bundle(string $school, string $ministry, string $date = '2026-06-30', int $students = 12): GovSchoolContingentSnapshot
    {
        return (new GovSchoolContingentSnapshot)->setDateFormat('Y-m-d H:i:s')->fill([
            'school_id' => $school, 'ministry_id' => $ministry, 'academic_year_id' => '01920000-0000-7000-8000-0000000005a1',
            'snapshot_date' => $date, 'form_regulation_ref' => '483/2025-09-16', 'form_okud' => '0609562', 'reporting_year_label' => '2025/2026',
            'students_total' => $students, 'students_by_grade' => ['1' => $students], 'admissions_count' => 1, 'withdrawals_count' => 0,
            'graduates_count' => 0, 'staff_total' => 4, 'gia_participants_count' => 3, 'gia_passed_count' => 2,
            'certificates_issued_count' => 2, 'certificates_with_honors_count' => 1, 'staff_by_category' => [], 'payload' => [],
            'payload_schema_version' => 'oo1-483-v2', 'submitted_at' => '2026-07-01T12:00:00Z', 'is_backfill' => false, 'completeness' => 'complete',
            'source_provenance' => ['contingent_counts' => ['completeness' => 'complete', 'revision' => 'synthetic-r1'],
                'report_counts' => ['completeness' => 'complete', 'revision' => 'synthetic-r1']],
        ]);
    }

    public function manifest(GovProjectionGeneration $generation, JurisdictionAuthorityCut $authority, array $jurisdictions): array
    {
        $this->io('manifest');
        $m = ['protocol' => 'government_reporting_source/1', 'consumer' => 'government', 'purpose' => 'government.reporting.capture',
            'synthetic' => true, 'generation_id' => $generation->id, 'snapshot_date' => $generation->window_from->toDateString(),
            'session_id' => $generation->id, 'source_epoch' => '01920000-0000-7000-8000-000000000111',
            'cut_id' => '01920000-0000-7000-8000-000000000112', 'initial_cursor' => '7', 'final_cursor' => '9', 'scan_through_cursor' => '9',
            'authority' => ['epoch' => $authority->epoch, 'cursor' => $authority->cursor], 'authority_digest' => AnnualReportProof::digest($jurisdictions),
            'scope_count' => count($jurisdictions), 'coverage' => 'complete', 'roster' => 'complete', 'authority_reconciliation' => 'complete',
            'datasets' => ['academic_year', 'contingent_counts', 'report_counts', 'gia'], 'status' => 'sealed'];
        foreach (['selection_hash', 'registration_hash', 'roster_digest', 'aggregate_digest', 'coverage_digest'] as $key) {
            $m[$key] = AnnualReportProof::digest(['synthetic', $key, $generation->window_from->toDateString()]);
        }
        $hash = hash_init('sha256');
        foreach ($jurisdictions as $school => $ministry) {
            $row = $this->row($m, $school, $ministry);
            hash_update($hash, AnnualReportProof::canonical(['school_id' => $school,
                'basis_digest' => AnnualReportProof::digest(AnnualReportProof::basis($row))])."\n");
        }
        $m['output_digest'] = 'sha256:'.hash_final($hash);

        return array_replace($m, $this->overrides);
    }

    private function row(array $m, string $school, ?string $ministry = null): GovSchoolContingentSnapshot
    {
        $row = isset($this->rows[$school]) ? clone $this->rows[$school] : self::bundle($school, $ministry ?? throw new \LogicException('Synthetic row missing'), $m['snapshot_date']);
        $row->source_provenance = [...$row->source_provenance, 'annual_basis' => ['synthetic' => true,
            'source_epoch' => $m['source_epoch'], 'source_cursor' => $m['final_cursor'], 'registration_hash' => $m['registration_hash'],
            'coverage_digest' => $m['coverage_digest'], 'datasets' => $m['datasets'], 'completeness' => 'complete']];
        $this->rows[$school] = $row;

        return $row;
    }

    public function snapshot(array $manifest, string $schoolId): GovSchoolContingentSnapshot
    {
        $this->io('snapshot:'.$schoolId);

        return $this->row($manifest, $schoolId);
    }

    public function reconcile(array $manifest, string $outputDigest, int $count): array
    {
        $this->io('reconcile');
        $expected = $manifest;
        unset($expected['status']);

        return ['manifest_digest' => AnnualReportProof::digest($expected), 'session_id' => $manifest['session_id'],
            'generation_id' => $manifest['generation_id'], 'output_digest' => $outputDigest, 'scope_count' => $count,
            'verdict' => 'match', 'receipt_status' => 'valid', 'synthetic' => true];
    }

    public function assertCurrent(array $manifest): void
    {
        $this->io('status');
        if (($manifest['synthetic'] ?? null) !== true) {
            throw new \LogicException('Synthetic fixture refuses real evidence.');
        }
    }

    public function release(array $manifest, array $receipt): void
    {
        $this->io('release');
    }

    private function io(string $phase): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Synthetic source IO under SQL lock');
        }
        $this->calls[] = $phase;
        if (! $this->available) {
            throw new \LogicException('Synthetic source unavailable/revoked/unknown');
        }
        ($this->observe ?? static fn () => null)($phase);
    }

    public static function publish(array $rows, string $key = 'synthetic'): GovProjectionGeneration
    {
        $source = new self($rows);
        app()->instance(AnnualReportSource::class, $source);
        $date = reset($rows)->snapshot_date->toDateString();
        $g = app(DispatchAnnualContingentSnapshot::class)->dispatch($key, $date);
        for ($i = 0; $i < count($rows) * 2 + 5 && $g->refresh()->status !== 'complete'; $i++) {
            app(BuildAnnualContingentSnapshotJob::class)->workNext($g->id);
        }
        if ($g->refresh()->status !== 'complete') {
            throw new \LogicException('Synthetic publication did not finish');
        }

        return $g;
    }
}
