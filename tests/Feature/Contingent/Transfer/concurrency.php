<?php

declare(strict_types=1);

use Contingent\Contracts\TransferProcess;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentTransfer;
use Database\Seeders\DatabaseSeeder;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;

$proofCompleted = false;
register_shutdown_function(function () use (&$proofCompleted): void {
    if (! $proofCompleted) {
        exit(1);
    }
});
$root = dirname(__DIR__, 4);
foreach (['APP_ENV' => 'testing', 'DB_DATABASE' => 'edufy_test', 'DB_URL' => '', 'FILESYSTEM_DISK' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
    putenv("{$key}={$value}");
}
require $root.'/vendor/autoload.php';
if (is_file($root.'/bootstrap/cache/config.php')) {
    throw new RuntimeException('Concurrency proof requires uncached testing configuration.');
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app['db']->connection();
$database = $db->selectOne('SELECT current_database() AS name')->name;
if (! $app->environment('testing') || ! preg_match('/^[a-z0-9_]+_test$/D', $database)
    || config('filesystems.default') !== 'testing' || config('filesystems.disks.testing.root') !== $app->storagePath('framework/testing')) {
    throw new RuntimeException('Actual *_test database and isolated testing storage are required.');
}
$tenant = app(TenantContext::class);

if (($argv[1] ?? '') === 'worker') {
    $input = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
    $db->select('SELECT set_config(?, ?, false)', ['application_name', $input['name']]);
    $tenant->runForSchool(schoolId: $input['school'], operation: function () use ($input, $db): void {
        try {
            $process = app(TransferProcess::class);
            $value = $input['operation'] === 'initiate'
                ? $process->initiate(payload: $input['payload'], actorId: $input['actor'])
                : $process->fire(edge: 'transfer.accept', transferId: $input['id'], payload: [], actorId: $input['actor']);
            $result = ['status' => 'succeeded', 'value' => $value];
        } catch (LogicException $error) {
            $result = ['status' => 'rejected', 'reason' => $error->getMessage()];
        }
        echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid, ...$result], JSON_THROW_ON_ERROR).PHP_EOL;
    });
    $proofCompleted = true;
    exit(0);
}

$app->make(DatabaseSeeder::class)->run();
User::created(function (User $user): void {
    foreach (NotificationChannel::cases() as $channel) {
        NotificationPreference::factory()->create(['user_id' => $user->id, 'category' => 'enrollment', 'channel' => $channel, 'is_enabled' => $channel === NotificationChannel::InApp]);
    }
});
$student = User::factory()->create();
$schools = [];
$actors = [];
foreach (range(0, 2) as $index) {
    $school = School::factory()->create();
    $actor = User::factory()->create();
    $schools[] = $school->id;
    $actors[] = $actor->id;
    $tenant->runForSchool(schoolId: $school->id, operation: function () use ($school, $actor, $student, $index): void {
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $actor->id, 'position' => 'admin']);
        if ($index < 2) {
            SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'status' => 'active', 'enrolled_at' => '2026-09-01']);
        }
    });
}

/** Both workers must reach a real lock barrier on independent connections before release. */
function transferRace(array $inputs, string $lock): array
{
    global $db, $root;
    $prefix = 'p64-'.bin2hex(random_bytes(6));
    $workers = [];
    $db->beginTransaction();
    $db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$lock]);
    try {
        foreach ($inputs as $index => $input) {
            $pipes = [];
            $input['name'] = $prefix.$index;
            $process = proc_open([PHP_BINARY, __FILE__, 'worker', json_encode($input, JSON_THROW_ON_ERROR)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            if (! is_resource($process)) {
                throw new RuntimeException('Cannot start PostgreSQL worker.');
            }
            fclose($pipes[0]);
            $workers[] = [$process, $pipes];
        }
        $deadline = microtime(true) + 15;
        do {
            $db->select('SELECT pg_stat_clear_snapshot()');
            $waiting = $db->select('SELECT pid FROM pg_stat_activity WHERE application_name IN (?, ?) AND wait_event_type = ?', [$prefix.'0', $prefix.'1', 'Lock']);
            if (count($waiting) === 2) {
                break;
            }
            usleep(25000);
        } while (microtime(true) < $deadline);
        if (count($waiting) !== 2 || $waiting[0]->pid === $waiting[1]->pid) {
            throw new RuntimeException('Two distinct PostgreSQL sessions must reach the lock barrier.');
        }
        $db->commit();
        $results = [];
        foreach ($workers as [$process, $pipes]) {
            stream_set_timeout($pipes[1], 15);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Worker failed: '.$error.$output);
            }
            $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }
        $statuses = array_column($results, 'status');
        sort($statuses);
        if ($statuses !== ['rejected', 'succeeded']) {
            throw new RuntimeException('Exactly one writer must succeed: '.json_encode($results, JSON_THROW_ON_ERROR));
        }

        return ['barrier_connections' => array_column($waiting, 'pid'), 'workers' => $results];
    } finally {
        if ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        foreach ($workers as [$process]) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }
}

$payload = ['student_id' => $student->id, 'from_school_id' => $schools[0], 'to_school_id' => $schools[2]];
$input = ['operation' => 'initiate', 'school' => $schools[0], 'actor' => $actors[0], 'payload' => $payload];
$initiate = transferRace(inputs: [$input, $input], lock: 'transfer:'.$student->id);
$tenant->runForSchool(schoolId: $schools[0], operation: function () use ($student, $actors): void {
    $rows = StudentTransfer::query()->where('student_id', $student->id)->get();
    if ($rows->count() !== 1) {
        throw new RuntimeException('Duplicate initiation must persist exactly one coordinator.');
    }
    app(TransferProcess::class)->fire(edge: 'transfer.cancel', transferId: $rows->firstOrFail()->id, payload: [], actorId: $actors[0]);
});
$ids = [];
foreach ([0, 1] as $index) {
    $ids[] = $tenant->runForSchool(schoolId: $schools[$index], operation: function () use ($schools, $actors, $student, $index): string {
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $student->id, 'from_school_id' => $schools[$index], 'to_school_id' => $schools[2]], actorId: $actors[$index]);
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $actors[$index]);
        $process->fire(edge: 'transfer.donor_release', transferId: $id, payload: ['agreed_exit_date' => '2026-09-15'], actorId: $actors[$index]);

        return $id;
    });
}
$inputs = array_map(fn (string $id): array => ['operation' => 'accept', 'school' => $schools[2], 'actor' => $actors[2], 'id' => $id], $ids);
$accept = transferRace(inputs: $inputs, lock: 'enrollment:'.$schools[2].':'.$student->id);
$counts = $tenant->runForSchool(schoolId: $schools[2], operation: fn (): array => [
    'active_recipient_episodes' => SchoolEnrollment::query()->where('student_id', $student->id)->whereIn('status', ['active', 'academic_leave'])->count(),
    'approved_coordinators' => StudentTransfer::query()->whereIn('id', $ids)->where('status', 'approved')->count(),
    'waiting_coordinators' => StudentTransfer::query()->whereIn('id', $ids)->where('status', 'pending_recipient')->count(),
    'opened_events' => DomainEventOutbox::query()->where('name', 'contingent.school_enrollment.opened')->get()->filter(fn (DomainEventOutbox $event): bool => $event->payload['student_id'] === $student->id)->count(),
]);
if ($counts !== ['active_recipient_episodes' => 1, 'approved_coordinators' => 1, 'waiting_coordinators' => 1, 'opened_events' => 1]) {
    throw new RuntimeException('Concurrent acceptance duplicated an episode or an event: '.json_encode($counts, JSON_THROW_ON_ERROR));
}
foreach ([0, 1] as $index) {
    $open = $tenant->runForSchool(schoolId: $schools[$index], operation: fn (): int => SchoolEnrollment::query()->where('student_id', $student->id)->where('status', 'active')->count());
    if ($open !== 1) {
        throw new RuntimeException('Acceptance must keep both donor episodes open.');
    }
}
echo json_encode(['database' => $database, 'duplicate_initiation' => $initiate, 'recipient_acceptance' => $accept, 'persisted' => $counts], JSON_THROW_ON_ERROR).PHP_EOL;
$tenant->clear();

$proofCompleted = true;
