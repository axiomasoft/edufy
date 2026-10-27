<?php

declare(strict_types=1);

use Contingent\Contracts\ContingentSourceCheckpoints;
use Contingent\Domain\Models\ReportingSourceObservation;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

function contingentCheckpointTenant(string $school, Closure $work): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $school), $work);
}

it('returns value-only contingent checkpoints for the exact school interval and retains undated employment gaps', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    contingentCheckpointTenant($other, fn () => SchoolStaff::factory()->create(['school_id' => $other, 'hired_at' => null]));
    contingentCheckpointTenant($school, function () use ($school): void {
        SchoolEnrollment::factory()->create(['school_id' => $school, 'enrolled_at' => '2026-09-01']);
        SchoolEnrollment::factory()->create(['school_id' => $school, 'enrolled_at' => '2026-10-11']);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2026-10-11']);
        $staff = SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => null]);
        $source = app(ContingentSourceCheckpoints::class);
        $first = $source->observe($school, '2026-09-01', '2026-10-10');
        expect(array_keys($first))->toBe(['school_id', 'period_from', 'period_to', 'source_revision', 'completeness', 'row_counts', 'gaps'])
            ->and($first)->toBe(json_decode(json_encode($first, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
            ->and($first['school_id'])->toBe($school)
            ->and($first['period_from'])->toBe('2026-09-01')
            ->and($first['period_to'])->toBe('2026-10-10')
            ->and($first['row_counts'])->toBe(['school_enrollments' => 1, 'class_enrollments' => 0, 'staff' => 1])
            ->and($first['gaps'])->toBe(['verified_opening_baseline_missing', 'authoritative_change_frontier_missing', 'undated_employment'])
            ->and($source->observe($school, '2026-09-01', '2026-10-10'))->toEqual($first)
            ->and(ReportingSourceObservation::query()->count())->toBe(1)
            ->and($source->observe($school, '2026-09-02', '2026-10-10')['source_revision'])->not->toBe($first['source_revision']);
        $staff->update(['hired_at' => '2026-09-01']);
        $next = $source->observe($school, '2026-09-01', '2026-10-10');
        expect($next['source_revision'])->not->toBe($first['source_revision'])
            ->and($next['gaps'])->not->toContain('undated_employment')
            ->and($next['completeness'])->toBe('partial');
    });
});

it('refuses truncated contingent source scans without recording a checkpoint', function (): void {
    $school = School::factory()->create()->id;
    contingentCheckpointTenant($school, function () use ($school): void {
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2026-09-01']);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => null]);
        expect(fn () => app(ContingentSourceCheckpoints::class)->observe($school, '2026-09-01', '2026-10-10', 1))->toThrow(LengthException::class)
            ->and(ReportingSourceObservation::query()->count())->toBe(0);
    });
});

it('enforces contingent source contract intervals row limits and tenant before recording evidence', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    $source = app(ContingentSourceCheckpoints::class);
    expect(fn () => $source->observe($school, '2026-09-01', '2026-10-10'))->toThrow(LogicException::class);
    contingentCheckpointTenant($school, function () use ($school, $other, $source): void {
        foreach ([['2026-10-11', '2026-10-10', 100], ['2025-01-01', '2026-01-02', 100],
            ['2026-02-30', '2026-03-01', 100], ['2026-09-01', '2026-10-10', 0], ['2026-09-01', '2026-10-10', 10001]] as [$from, $to, $limit]) {
            expect(fn () => $source->observe($school, $from, $to, $limit))->toThrow(InvalidArgumentException::class);
        }
        expect(fn () => $source->observe($other, '2026-09-01', '2026-10-10'))->toThrow(LogicException::class)
            ->and(ReportingSourceObservation::query()->count())->toBe(0);
    });
});

it('prevents a contingent source observation from being promoted through a direct owner update', function (): void {
    $school = School::factory()->create()->id;
    contingentCheckpointTenant($school, function () use ($school): void {
        app(ContingentSourceCheckpoints::class)->observe($school, '2026-09-01', '2026-10-10');
        $observation = ReportingSourceObservation::query()->sole();
        expect(fn () => DB::transaction(fn () => $observation->update(['completeness' => 'complete'])))->toThrow(QueryException::class)
            ->and($observation->fresh()->completeness)->toBe('partial');
    });
});

it('refuses populated contingent source rollback and permits empty migration reapply', function (): void {
    $school = School::factory()->create()->id;
    $root = dirname(__DIR__, 6);
    $migration = require $root.'/modules/school/Contingent/database/migrations/2026_10_28_020001_create_idt_reporting_source_observations.php';
    $migration->down();
    $migration->up();
    contingentCheckpointTenant($school, function () use ($school, $migration): void {
        app(ContingentSourceCheckpoints::class)->observe($school, '2026-09-01', '2026-10-10');
        expect(fn () => $migration->down())->toThrow(QueryException::class)
            ->and(ReportingSourceObservation::query()->count())->toBe(1);
    });
});
