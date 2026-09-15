<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\SetDefinitionsSeeder;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Timetable\Contracts\TimetableEntryInput;
use Timetable\Contracts\TimetableWriter;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

// Standalone proof: two committed-fixture connections cross the writer's real advisory-lock barrier.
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
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-13 10:00:00', 'UTC'));
$tenant = app(TenantContext::class);

if (($argv[1] ?? '') === 'worker') {
    $db->select('SELECT set_config(?, ?, false)', ['application_name', $argv[3]]);
    $attributes = json_decode(base64_decode($argv[4], strict: true), true, flags: JSON_THROW_ON_ERROR);

    try {
        $tenant->runForSchool(
            schoolId: $argv[2],
            operation: fn (): string => app(TimetableWriter::class)->createEntry(new TimetableEntryInput($attributes)),
        );
        $result = 'created';
    } catch (ValidationException) {
        $result = 'rejected';
    }

    echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid, 'result' => $result], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

(new SetScopeLevelsSeeder)->run();
(new SetDefinitionsSeeder)->run();
SetScopeLevel::query()->where('key', 'school')->update(['is_active' => true]);
$school = Model::withoutEvents(fn (): School => School::factory()->create());
$settings = app(SettingsPort::class);
$tenant->runForSchool(
    schoolId: $school->id,
    operation: fn (): mixed => $settings->put(key: 'sch.room_overlap_check_mode', level: 'school', scopeId: $school->id, value: 'enforce'),
);
$payloads = $tenant->runForSchool(schoolId: $school->id, operation: function () use ($school): array {
    return Model::withoutEvents(function () use ($school): array {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        ClassGroup::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'class_id' => $class->id]);
        $teacher = User::factory()->create();
        $room = Room::factory()->create(['school_id' => $school->id]);
        $bells = BellSchedule::factory()->create(['school_id' => $school->id]);
        $period = Period::factory()->create(['school_id' => $school->id, 'bell_schedule_id' => $bells->id, 'starts_at' => '09:00:00', 'ends_at' => '09:45:00']);
        $payloads = [];

        foreach ([1, 2] as $ordinal) {
            $subject = ClassSubject::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'group_id' => null,
                'discipline_id' => Discipline::factory()->create()->id,
                'teacher_id' => $teacher->id,
            ]);
            $payloads[] = [
                'school_id' => $school->id, 'class_id' => $class->id, 'group_id' => null,
                'class_subject_id' => $subject->id, 'weekday' => 7, 'period_id' => $period->id,
                'room_id' => $room->id, 'teacher_id' => $teacher->id,
                'substitution_for_teacher_id' => null, 'substitution_reason' => null,
                'week_parity' => 'any', 'valid_from' => '2026-09-13', 'valid_to' => null,
            ];
        }

        return $payloads;
    });
});

$workers = [];
$db->beginTransaction();
$db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['timetable:'.$school->id]);
$prefix = 'p34-'.bin2hex(random_bytes(6));
try {
    foreach ($payloads as $index => $payload) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $school->id, $prefix.$index, base64_encode(json_encode($payload, JSON_THROW_ON_ERROR))], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start independent worker.');
        }
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
    }
    $deadline = microtime(true) + 15;
    do {
        $db->select('SELECT pg_stat_clear_snapshot()');
        $waiting = $db->select('SELECT pid FROM pg_stat_activity WHERE application_name IN (?, ?) AND wait_event_type = ? AND wait_event = ?', [$prefix.'0', $prefix.'1', 'Lock', 'advisory']);
        if (count($waiting) === 2) {
            break;
        }
        usleep(25000);
    } while (microtime(true) < $deadline);
    if (count($waiting) !== 2 || $waiting[0]->pid === $waiting[1]->pid) {
        throw new RuntimeException('Both distinct PostgreSQL connections must reach the writer barrier.');
    }
    $db->commit();
    $results = [];
    foreach ($workers as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Concurrent writer failed: '.$error.$output);
        }
        try {
            $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Concurrent writer returned invalid JSON: '.$output, previous: $exception);
        }
    }
    $persisted = $tenant->runForSchool(schoolId: $school->id, operation: fn (): int => TimetableEntry::query()->count());
    $outcomes = array_count_values(array_column($results, 'result'));
    if (($outcomes['created'] ?? 0) !== 1 || ($outcomes['rejected'] ?? 0) !== 1 || $persisted !== 1) {
        throw new RuntimeException('Concurrent overlap writes must create one entry and reject one rival.');
    }
    echo json_encode(['database' => $database, 'barrier_connections' => array_column($waiting, 'pid'), 'workers' => $results, 'persisted' => $persisted], JSON_THROW_ON_ERROR).PHP_EOL;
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
