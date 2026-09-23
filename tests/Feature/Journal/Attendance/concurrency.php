<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Queue;
use Journal\Contracts\AbsenceInput;
use Journal\Contracts\AttendanceInput;
use Journal\Contracts\AttendanceWriter;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\AttendanceEpisodeEffect;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\DomainEventOutbox;
use Tests\Feature\Journal\Marks\JournalFixture;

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
    $db->select('SELECT set_config(?, ?, false)', ['application_name', $argv[5]]);
    $tenant->runForSchool(schoolId: $argv[2], operation: function () use ($argv, $db): void {
        $writer = app(AttendanceWriter::class);
        $count = $argv[6] === 'confirm'
            ? $writer->apply(episodeId: $argv[3], actorId: $argv[4], confirm: true)
            : $writer->mark(sessionId: $argv[8], marks: [new AttendanceInput(studentId: $argv[7], status: 'absent')], actorId: $argv[4]);
        echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid, 'mode' => $argv[6], 'affected' => $count], JSON_THROW_ON_ERROR).PHP_EOL;
    });
    exit(0);
}

$proofs = [];
foreach ([['confirm', 'confirm'], ['confirm', 'manual']] as $modes) {
    $f = JournalFixture::make(conduct: false);
    $episode = JournalFixture::run(fixture: $f, operation: fn () => app(AttendanceWriter::class)->declare(input: new AbsenceInput(studentId: $f['student']->id, startsOn: '2026-09-14', endsOn: '2026-09-14', reason: 'sick'), actorId: $f['teacher']->id));
    $before = JournalFixture::run(fixture: $f, operation: fn () => DomainEventOutbox::query()->where('name', 'journal.absence_episode.applied')->count());
    $workers = [];
    $prefix = 'p44-'.bin2hex(random_bytes(6));
    $db->beginTransaction();
    $db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$f['school']->id.':attendance:'.$f['student']->id]);
    try {
        foreach ($modes as $i => $mode) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, __FILE__, 'worker', $f['school']->id, $episode, $f['teacher']->id, $prefix.$i, $mode, $f['student']->id, $f['session']->id], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            if (! is_resource($process)) {
                throw new RuntimeException('Cannot start independent worker.');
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
            throw new RuntimeException('Two real PostgreSQL connections must reach the advisory lock barrier.');
        }
        $db->commit();
        $results = [];
        foreach ($workers as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Worker failed: '.$error.$output);
            }
            $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }
        $persisted = JournalFixture::run(fixture: $f, operation: function () use ($f, $before): array {
            $row = Attendance::query()->where('student_id', $f['student']->id)->sole();

            return ['status' => $row->status->value, 'source' => $row->source, 'effects' => AttendanceEpisodeEffect::query()->where('student_id', $f['student']->id)->count(), 'new_applied_events' => DomainEventOutbox::query()->where('name', 'journal.absence_episode.applied')->count() - $before];
        });
        $expected = $modes[1] === 'manual' ? ['absent', 'manual'] : ['excused', 'episode'];
        if ([$persisted['status'], $persisted['source']] !== $expected || $persisted['effects'] !== 1 || $persisted['new_applied_events'] !== 1) {
            throw new RuntimeException('Race violated source priority, idempotency or transactional outbox.');
        }
        $proofs[] = ['modes' => $modes, 'barrier_connections' => array_column($waiting, 'pid'), 'workers' => $results, 'persisted' => $persisted];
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
        $tenant->clear();
    }
}
echo json_encode(['database' => $database, 'proofs' => $proofs], JSON_THROW_ON_ERROR).PHP_EOL;
