<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\Queue;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\Mark;
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\ScriptedFiles;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;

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
    $db->select('SELECT set_config(?, ?, false)', ['application_name', $argv[5]]);
    $tenant->runFor(new TenantKey('school', $argv[2]), function () use ($argv, $db): void {
        try {
            $mark = app(MarkWriter::class)->correct(markId: $argv[3], value: '4', actorId: $argv[4]);
            $outcome = ['status' => 'corrected', 'id' => $mark->id];
        } catch (JournalException $e) {
            $outcome = ['status' => 'rejected', 'reason' => $e->getMessage()];
        }
        echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid, ...$outcome], JSON_THROW_ON_ERROR).PHP_EOL;
    });
    exit(0);
}

$f = JournalFixture::make();
$mark = JournalFixture::run(fixture: $f, operation: fn () => app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id));
$workers = [];
$db->beginTransaction();
$tenant->runFor(new TenantKey('school', $f['school']->id), fn () => Mark::query()->whereKey($mark->id)->lockForUpdate()->firstOrFail());
$prefix = 'p42-'.bin2hex(random_bytes(6));
try {
    foreach (['A', 'B'] as $name) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $f['school']->id, $mark->id, $f['teacher']->id, $prefix.$name], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start independent worker.');
        }
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
    }
    $deadline = microtime(true) + 15;
    do {
        $db->select('SELECT pg_stat_clear_snapshot()');
        $waiting = $db->select('SELECT pid FROM pg_stat_activity WHERE application_name IN (?, ?) AND wait_event_type = ?', [$prefix.'A', $prefix.'B', 'Lock']);
        if (count($waiting) === 2) {
            break;
        }
        usleep(25000);
    } while (microtime(true) < $deadline);
    if (count($waiting) !== 2 || $waiting[0]->pid === $waiting[1]->pid) {
        throw new RuntimeException('Both distinct PostgreSQL connections must reach the row-lock barrier.');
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
    $counts = JournalFixture::run(fixture: $f, operation: fn (): array => [
        'versions' => Mark::query()->where('student_id', $f['student']->id)->count(),
        'correction_events' => DomainEventOutbox::query()->where('name', 'journal.mark.corrected')->count(),
    ]);
    $statuses = array_column($results, 'status');
    sort($statuses);
    if ($statuses !== ['corrected', 'rejected'] || $counts !== ['versions' => 2, 'correction_events' => 1]) {
        throw new RuntimeException('Concurrent correction must create one version and one event, and reject the stale writer.');
    }
    echo json_encode(['database' => $database, 'barrier_connections' => array_column($waiting, 'pid'), 'workers' => $results, 'persisted' => $counts], JSON_THROW_ON_ERROR).PHP_EOL;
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
