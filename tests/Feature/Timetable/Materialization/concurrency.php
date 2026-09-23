<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Queue;
use Journal\Domain\Models\ClassSession;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Domain\Models\SetDefinition;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Timetable\Application\Materialization\MaterializeSchedule;
use Timetable\Contracts\ClassSessionWriter;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

// Standalone proof: two committed-fixture connections wait at one real PostgreSQL barrier.
$root = dirname(__DIR__, 4);
foreach (['APP_ENV' => 'testing', 'DB_DATABASE' => 'edufy_test', 'DB_URL' => '', 'FILESYSTEM_DISK' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
    putenv("{$key}={$value}");
}
require $root.'/vendor/autoload.php';
if (is_file($root.'/bootstrap/cache/config.php')) {
    throw new RuntimeException('Concurrent test requires uncached testing configuration.');
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app['db']->connection();
$database = $db->selectOne('SELECT current_database() AS name')->name;
if ($app->environment() !== 'testing' || ! preg_match('/^[a-z0-9_]+_test$/D', $database)
    || config('filesystems.default') !== 'testing' || config('filesystems.disks.testing.root') !== $app->storagePath('framework/testing')) {
    throw new RuntimeException('Concurrent test requires actual *_test database and isolated testing storage.');
}
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
Queue::fake();
$tenant = app(TenantContext::class);

if (($argv[1] ?? '') === 'worker') {
    $db->select('SELECT set_config(?, ?, false)', ['application_name', $argv[3]]);
    $result = app(MaterializeSchedule::class)->execute(schoolId: $argv[2], from: '2026-09-14', to: '2026-09-14');
    echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid, 'counts' => $result->counts()], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

(new SetScopeLevelsSeeder)->run();
foreach ([['sch.materialization_horizon_days', 'int', 14, ['min' => 1, 'max' => 90]], ['sch.week_parity_rule', 'enum', 'iso_calendar_week', ['enum' => ['iso_calendar_week', 'term_relative']]]] as [$key, $type, $default, $constraints]) {
    SetDefinition::query()->firstOrCreate(['key' => $key], ['category' => 'schedule', 'value_type' => $type, 'default_value' => $default, 'constraints' => $constraints, 'scope_levels' => ['school'], 'description' => 'Настройка фикстуры материализации', 'is_active' => true]);
}
$school = Model::withoutEvents(fn () => School::factory()->create());
$tenant->runForSchool(schoolId: $school->id, operation: function () use ($school): void {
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
    $counts = $tenant->runForSchool(schoolId: $school->id, operation: fn (): array => [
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
