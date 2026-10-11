<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Queue;
use Journal\Domain\Models\ClassSession;
use Journal\Tests\Support\ScriptedFiles;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;
use SchoolOrg\Tests\Support\SchoolPolicy;
use Timetable\Application\Materialization\MaterializeSchedule;
use Timetable\Contracts\ClassSessionWriter;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

// Standalone proof: two committed-fixture connections wait at one real PostgreSQL barrier.
$root = dirname(__DIR__, 6);
$app = require $root.'/modules/school/SchoolOrg/tests/Support/worker-bootstrap.php';
// C1.1: the Files owner is scripted in this process too (session/statement archival holds).
ScriptedFiles::current();
$db = $app['db']->connection();
$database = $db->selectOne('SELECT current_database() AS name')->name;
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
Queue::fake();
$tenant = app(TenantContext::class);

if (($argv[1] ?? '') === 'worker') {
    $db->select('SELECT set_config(?, ?, false)', ['application_name', $argv[3]]);
    $result = app(MaterializeSchedule::class)->execute(schoolId: $argv[2], from: '2026-09-14', to: '2026-09-14');
    echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid, 'counts' => $result->counts()], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

// C1.1: the school's policy snapshot replaces Platform's set definitions; the school is created without events.
$materializationPolicy = [
    'sch.materialization_horizon_days' => 14,
    'sch.week_parity_rule' => 'iso_calendar_week',
];
$school = Model::withoutEvents(fn () => School::factory()->create());
SchoolPolicy::forSchool($school->id, $materializationPolicy);
$tenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
    Model::withoutEvents(function () use ($school): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        $teacher = User::factory()->create();
        $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'group_id' => null,
            'teacher_id' => $teacher->id, 'discipline_id' => Discipline::factory()->create()->id]);
        $bells = BellSchedule::factory()->create(['school_id' => $school->id]);
        $period = Period::factory()->create(['school_id' => $school->id, 'bell_schedule_id' => $bells->id]);
        TimetableEntry::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'group_id' => null,
            'class_subject_id' => $subject->id, 'period_id' => $period->id, 'room_id' => null,
            'weekday' => 1, 'valid_from' => '2026-09-01', 'valid_to' => null]);
    });
});

$workers = [];
$db->beginTransaction();
$db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['timetable:'.$school->id.':2026-09-14']);
$prefix = 'p33-'.bin2hex(random_bytes(6));
try {
    foreach (['A', 'B'] as $name) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $school->id, $prefix.$name], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start independent worker.');
        }
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
    }
    $deadline = microtime(true) + 15;
    do {
        $db->select('SELECT pg_stat_clear_snapshot()');
        $waiting = $db->select('SELECT pid FROM pg_stat_activity WHERE application_name IN (?, ?) AND wait_event_type = ? AND wait_event = ?', [$prefix.'A', $prefix.'B', 'Lock', 'advisory']);
        if (count($waiting) === 2) {
            break;
        }
        usleep(25000);
    } while (microtime(true) < $deadline);
    if (count($waiting) !== 2 || $waiting[0]->pid === $waiting[1]->pid) {
        throw new RuntimeException('Both distinct PostgreSQL connections must reach the barrier.');
    }
    $db->commit();
    $results = [];
    foreach ($workers as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Concurrent worker failed: '.$error.$output);
        }
        $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
    $counts = $tenant->runFor(new TenantKey('school', $school->id), fn (): array => [
        'sessions' => ClassSession::query()->count(),
        'events' => DomainEventOutbox::query()->where('name', 'timetable.sessions.materialized')->count(),
    ]);
    if (array_sum(array_column(array_column($results, 'counts'), 'created')) !== 1
        || array_sum(array_column(array_column($results, 'counts'), 'skipped')) !== 1
        || $counts !== ['sessions' => 1, 'events' => 1]) {
        throw new RuntimeException('Concurrent materialization must create one session and one event; retry must skip.');
    }
    echo json_encode(['database' => $database, 'writer_adapter' => get_class(app(ClassSessionWriter::class)), 'barrier_connections' => array_column($waiting, 'pid'), 'workers' => $results, 'persisted' => $counts], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    if ($db->transactionLevel() > 0) {
        $db->rollBack();
        foreach ($workers as [$process]) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }
    $tenant->clear();
}
