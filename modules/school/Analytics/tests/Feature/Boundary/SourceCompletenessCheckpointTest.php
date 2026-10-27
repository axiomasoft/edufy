<?php

declare(strict_types=1);

use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Analytics\Infrastructure\Government\GovernmentSchoolFactsFeedReader;
use Analytics\Infrastructure\Messaging\SchoolFactsPublisher;
use Contingent\Domain\Models\ReportingSourceObservation as ContingentObservation;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Infrastructure\Reporting\ContingentSourceCheckpoints;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\ReportingSourceObservation as JournalObservation;
use Journal\Infrastructure\Reporting\JournalSourceCheckpoints;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(RefreshDatabase::class);

function sourceCheckpointTenant(string $school, Closure $work): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $school), $work);
}

function sourceCheckpointSession(string $school): ClassSession
{
    $year = AcademicYear::factory()->create(['school_id' => $school]);
    $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id]);
    $subject = ClassSubject::factory()->create(['school_id' => $school, 'class_id' => $class->id, 'group_id' => null, 'discipline_id' => Discipline::factory()]);

    return ClassSession::factory()->create(['school_id' => $school, 'class_subject_id' => $subject->id]);
}

it('checkpoints empty journal inputs as partial and tracks row corrections without trusting an aggregate', function (): void {
    $school = School::factory()->create()->id;
    sourceCheckpointTenant($school, function () use ($school): void {
        $source = app(JournalSourceCheckpoints::class);
        $empty = $source->observe($school, '2026-10-10');
        expect($empty->completeness)->toBe('partial')
            ->and($empty->row_counts)->toBe(['attendance' => 0, 'marks' => 0])
            ->and($empty->gaps)->toContain('authoritative_daily_closure_missing')
            ->and($source->observe($school, '2026-10-10')->id)->toBe($empty->id);
        $session = sourceCheckpointSession($school);
        $attendance = Attendance::factory()->create(['school_id' => $school, 'class_session_id' => $session->id, 'date' => '2026-10-10', 'status' => 'present']);
        $first = $source->observe($school, '2026-10-10');
        $attendance->update(['status' => 'absent']);
        $corrected = $source->observe($school, '2026-10-10');
        expect($first->source_revision)->not->toBe($empty->source_revision)
            ->and($corrected->source_revision)->not->toBe($first->source_revision)
            ->and($corrected->row_counts)->toBe($first->row_counts)
            ->and($corrected->completeness)->toBe('partial')
            ->and(JournalObservation::query()->count())->toBe(3)
            ->and(SchoolAnalyticsDaily::query()->count())->toBe(0);
        $scale = GradeScale::factory()->create(['school_id' => $school]);
        Mark::factory()->create(['school_id' => $school, 'class_subject_id' => $session->class_subject_id, 'scale_id' => $scale->id, 'created_at' => '2026-10-10T12:00:00Z']);
        $marked = $source->observe($school, '2026-10-10');
        expect($marked->row_counts['marks'])->toBe(1)
            ->and($marked->source_revision)->not->toBe($corrected->source_revision);
    });
});

it('bounds contingent observations to the exact school interval and retains undated employment as a gap', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    sourceCheckpointTenant($other, fn () => SchoolStaff::factory()->create(['school_id' => $other, 'hired_at' => null]));
    sourceCheckpointTenant($school, function () use ($school): void {
        SchoolEnrollment::factory()->create(['school_id' => $school, 'enrolled_at' => '2026-09-01']);
        SchoolEnrollment::factory()->create(['school_id' => $school, 'enrolled_at' => '2026-10-11']);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2026-10-11']);
        $staff = SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => null]);
        $source = app(ContingentSourceCheckpoints::class);
        $first = $source->observe($school, '2026-09-01', '2026-10-10');
        expect($first->row_counts)->toBe(['school_enrollments' => 1, 'class_enrollments' => 0, 'staff' => 1])
            ->and($first->gaps)->toContain('undated_employment', 'verified_opening_baseline_missing', 'authoritative_change_frontier_missing')
            ->and($source->observe($school, '2026-09-01', '2026-10-10')->id)->toBe($first->id)
            ->and($source->observe($school, '2026-09-02', '2026-10-10')->source_revision)->not->toBe($first->source_revision);
        $staff->update(['hired_at' => '2026-09-01']);
        $next = $source->observe($school, '2026-09-01', '2026-10-10');
        expect($next->source_revision)->not->toBe($first->source_revision)
            ->and($next->gaps)->not->toContain('undated_employment')
            ->and($next->completeness)->toBe('partial');
    });
});

it('refuses truncated source scans without recording a checkpoint', function (): void {
    $school = School::factory()->create()->id;
    sourceCheckpointTenant($school, function () use ($school): void {
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2026-09-01']);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => null]);
        $session = sourceCheckpointSession($school);
        Attendance::factory()->count(2)->create(['school_id' => $school, 'class_session_id' => $session->id, 'date' => '2026-10-10']);
        expect(fn () => app(ContingentSourceCheckpoints::class)->observe($school, '2026-09-01', '2026-10-10', 1))->toThrow(LengthException::class)
            ->and(fn () => app(JournalSourceCheckpoints::class)->observe($school, '2026-10-10', 1))->toThrow(LengthException::class)
            ->and(ContingentObservation::query()->count())->toBe(0)
            ->and(JournalObservation::query()->count())->toBe(0);
    });
});

it('refuses invalid intervals and cross school collection before recording evidence', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    sourceCheckpointTenant($school, function () use ($school, $other): void {
        $source = app(ContingentSourceCheckpoints::class);
        foreach ([['2026-10-11', '2026-10-10', 100], ['2025-01-01', '2026-01-02', 100],
            ['2026-02-30', '2026-03-01', 100], ['2026-09-01', '2026-10-10', 10001]] as [$from, $to, $limit]) {
            expect(fn () => $source->observe($school, $from, $to, $limit))->toThrow(InvalidArgumentException::class);
        }
        expect(fn () => $source->observe($other, '2026-09-01', '2026-10-10'))->toThrow(LogicException::class)
            ->and(fn () => app(JournalSourceCheckpoints::class)->observe($school, '2026-02-30'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(JournalSourceCheckpoints::class)->observe($other, '2026-10-10'))->toThrow(LogicException::class)
            ->and(ContingentObservation::query()->count())->toBe(0)
            ->and(JournalObservation::query()->count())->toBe(0);
    });
});

it('prevents observations from being promoted to complete even through a direct owner update', function (): void {
    $school = School::factory()->create()->id;
    sourceCheckpointTenant($school, function () use ($school): void {
        $journal = app(JournalSourceCheckpoints::class)->observe($school, '2026-10-10');
        $contingent = app(ContingentSourceCheckpoints::class)->observe($school, '2026-09-01', '2026-10-10');
        foreach ([$journal, $contingent] as $observation) {
            expect(fn () => DB::transaction(fn () => $observation->update(['completeness' => 'complete'])))->toThrow(QueryException::class);
            expect($observation->fresh()->completeness)->toBe('partial');
        }
    });
});

it('collects explicit source checkpoints without publication or changing missing and partial feeds', function (): void {
    $school = School::factory()->create()->id;
    $options = ['--school' => $school, '--from' => '2026-10-10', '--to' => '2026-10-10'];
    $this->artisan('analytics:school-fact-sources-observe', $options + ['--source' => 'journal'])->assertSuccessful();
    $this->artisan('analytics:school-fact-sources-observe', $options + ['--source' => 'contingent'])->assertSuccessful();
    sourceCheckpointTenant($school, function () use ($school): void {
        $feed = app(GovernmentSchoolFactsFeedReader::class);
        expect($feed->daily($school, '2026-10-10', 5)['meta']['completeness'])->toBe('missing')
            ->and($feed->contingent($school, '2026-10-10', '2026-10-10')['meta']['completeness'])->toBe('partial')
            ->and(JournalObservation::query()->count())->toBe(1)
            ->and(ContingentObservation::query()->count())->toBe(1);
    });
    expect(DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->count())->toBe(0);
    $this->artisan('analytics:school-fact-sources-observe', array_replace($options, ['--source' => 'journal', '--to' => '2026-10-11']))->assertFailed();
});

it('refuses populated source observation rollback and permits empty migration reapply', function (): void {
    $school = School::factory()->create()->id;
    $root = dirname(__DIR__, 6);
    $journal = require $root.'/modules/school/Journal/database/migrations/2026_10_28_020000_create_jrn_reporting_source_observations.php';
    $contingent = require $root.'/modules/school/Contingent/database/migrations/2026_10_28_020001_create_idt_reporting_source_observations.php';
    foreach ([$journal, $contingent] as $migration) {
        $migration->down();
        $migration->up();
    }
    sourceCheckpointTenant($school, function () use ($school, $journal, $contingent): void {
        app(JournalSourceCheckpoints::class)->observe($school, '2026-10-10');
        app(ContingentSourceCheckpoints::class)->observe($school, '2026-09-01', '2026-10-10');
        foreach ([$journal, $contingent] as $migration) {
            expect(fn () => $migration->down())->toThrow(QueryException::class);
        }
        expect(JournalObservation::query()->count())->toBe(1)->and(ContingentObservation::query()->count())->toBe(1);
    });
});
