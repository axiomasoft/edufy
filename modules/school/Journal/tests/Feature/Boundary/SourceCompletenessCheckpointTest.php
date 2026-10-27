<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\JournalSourceCheckpoints;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\ReportingSourceObservation;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(RefreshDatabase::class);

function journalCheckpointTenant(string $school, Closure $work): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $school), $work);
}

function journalCheckpointSession(string $school): ClassSession
{
    $year = AcademicYear::factory()->create(['school_id' => $school]);
    $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id]);
    $subject = ClassSubject::factory()->create(['school_id' => $school, 'class_id' => $class->id, 'group_id' => null, 'discipline_id' => Discipline::factory()]);

    return ClassSession::factory()->create(['school_id' => $school, 'class_subject_id' => $subject->id]);
}

it('returns value-only partial journal checkpoints and tracks corrections through the owner contract', function (): void {
    $school = School::factory()->create()->id;
    journalCheckpointTenant($school, function () use ($school): void {
        $source = app(JournalSourceCheckpoints::class);
        $empty = $source->observe($school, '2026-10-10');
        expect(array_keys($empty))->toBe(['school_id', 'period_from', 'period_to', 'source_revision', 'completeness', 'row_counts', 'gaps'])
            ->and($empty)->toBe(json_decode(json_encode($empty, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
            ->and($empty['school_id'])->toBe($school)
            ->and($empty['period_from'])->toBe('2026-10-10')
            ->and($empty['period_to'])->toBe('2026-10-10')
            ->and($empty['completeness'])->toBe('partial')
            ->and($empty['row_counts'])->toBe(['attendance' => 0, 'marks' => 0])
            ->and($empty['gaps'])->toBe(['authoritative_daily_closure_missing'])
            ->and($source->observe($school, '2026-10-10'))->toEqual($empty)
            ->and(ReportingSourceObservation::query()->count())->toBe(1);
        $session = journalCheckpointSession($school);
        $attendance = Attendance::factory()->create(['school_id' => $school, 'class_session_id' => $session->id, 'date' => '2026-10-10', 'status' => 'present']);
        Attendance::factory()->create(['school_id' => $school, 'class_session_id' => $session->id, 'date' => '2026-10-11']);
        $first = $source->observe($school, '2026-10-10');
        $attendance->update(['status' => 'absent']);
        $corrected = $source->observe($school, '2026-10-10');
        expect($first['source_revision'])->not->toBe($empty['source_revision'])
            ->and($first['row_counts'])->toBe(['attendance' => 1, 'marks' => 0])
            ->and($corrected['source_revision'])->not->toBe($first['source_revision'])
            ->and($corrected['row_counts'])->toBe($first['row_counts'])
            ->and($corrected['completeness'])->toBe('partial')
            ->and(ReportingSourceObservation::query()->count())->toBe(3);
        $scale = GradeScale::factory()->create(['school_id' => $school]);
        Mark::factory()->create(['school_id' => $school, 'class_subject_id' => $session->class_subject_id, 'scale_id' => $scale->id, 'created_at' => '2026-10-10T12:00:00Z']);
        $marked = $source->observe($school, '2026-10-10');
        expect($marked['row_counts']['marks'])->toBe(1)
            ->and($marked['source_revision'])->not->toBe($corrected['source_revision']);
    });
});

it('refuses truncated journal source scans without recording a checkpoint', function (): void {
    $school = School::factory()->create()->id;
    journalCheckpointTenant($school, function () use ($school): void {
        $session = journalCheckpointSession($school);
        Attendance::factory()->count(2)->create(['school_id' => $school, 'class_session_id' => $session->id, 'date' => '2026-10-10']);
        expect(fn () => app(JournalSourceCheckpoints::class)->observe($school, '2026-10-10', 1))->toThrow(LengthException::class)
            ->and(ReportingSourceObservation::query()->count())->toBe(0);
    });
});

it('enforces journal source contract dates row limits and tenant before recording evidence', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    $source = app(JournalSourceCheckpoints::class);
    expect(fn () => $source->observe($school, '2026-10-10'))->toThrow(LogicException::class);
    journalCheckpointTenant($school, function () use ($school, $other, $source): void {
        foreach ([['2026-02-30', 100], ['2026-10-10', 0], ['2026-10-10', 10001]] as [$day, $limit]) {
            expect(fn () => $source->observe($school, $day, $limit))->toThrow(InvalidArgumentException::class);
        }
        expect(fn () => $source->observe($other, '2026-10-10'))->toThrow(LogicException::class)
            ->and(ReportingSourceObservation::query()->count())->toBe(0);
    });
});

it('prevents a journal source observation from being promoted through a direct owner update', function (): void {
    $school = School::factory()->create()->id;
    journalCheckpointTenant($school, function () use ($school): void {
        app(JournalSourceCheckpoints::class)->observe($school, '2026-10-10');
        $observation = ReportingSourceObservation::query()->sole();
        expect(fn () => DB::transaction(fn () => $observation->update(['completeness' => 'complete'])))->toThrow(QueryException::class)
            ->and($observation->fresh()->completeness)->toBe('partial');
    });
});

it('refuses populated journal source rollback and permits empty migration reapply', function (): void {
    $school = School::factory()->create()->id;
    $root = dirname(__DIR__, 6);
    $migration = require $root.'/modules/school/Journal/database/migrations/2026_10_28_020000_create_jrn_reporting_source_observations.php';
    $migration->down();
    $migration->up();
    journalCheckpointTenant($school, function () use ($school, $migration): void {
        app(JournalSourceCheckpoints::class)->observe($school, '2026-10-10');
        expect(fn () => $migration->down())->toThrow(QueryException::class)
            ->and(ReportingSourceObservation::query()->count())->toBe(1);
    });
});
