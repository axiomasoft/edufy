<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\ScriptedFiles;
use SchoolOrg\Tests\Support\SchoolPolicy;

$root = dirname(__DIR__, 6);
$app = require $root.'/modules/school/SchoolOrg/tests/Support/worker-bootstrap.php';
// C1.1: the Files owner is scripted in this process too (session/statement archival holds).
ScriptedFiles::current();
$database = $app['db']->connection()->selectOne('SELECT current_database() AS name')->name;
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));

if (($argv[1] ?? '') === 'worker') {
    app(TenantContext::class)->runFor(new TenantKey('school', $argv[2]), function () use ($argv): void {
        try {
            app(TermMarkFinalizer::class)->finalize(studentId: $argv[3], termId: $argv[4], classSubjectIds: [$argv[6]], actorId: $argv[5], confirmed: true);
            echo json_encode(['status' => 'finalized'], JSON_THROW_ON_ERROR).PHP_EOL;
        } catch (Throwable) {
            echo json_encode(['status' => 'rejected'], JSON_THROW_ON_ERROR).PHP_EOL;
        }
    });

    exit(0);
}

// C1.1: the school's policy snapshot replaces Platform's set definitions (JournalFixture::make() seeds every new school).
$termMarkPolicy = [
    'jrn.term_mark_finalization_mode' => 'teacher_confirm',
    'jrn.retake_counting_rule' => 'latest_attempt',
    'jrn.term_calculation_weighting' => 'mark_and_category_weight',
    'jrn.grade_rounding_mode' => 'round_half_up',
    'jrn.pass_fail_term_rule' => 'all_pass_required',
];

$fixture = JournalFixture::make();
SchoolPolicy::forSchool($fixture['school']->id, $termMarkPolicy);
JournalFixture::run(fixture: $fixture, operation: fn () => app(MarkWriter::class)->record(input: JournalFixture::input(fixture: $fixture, value: '4'), actorId: $fixture['teacher']->id));
$workers = [];
try {
    foreach (['A', 'B'] as $_) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $fixture['school']->id, $fixture['student']->id, $fixture['term']->id, $fixture['teacher']->id, $fixture['subject']->id], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start independent worker.');
        }
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
    }
    $results = [];
    foreach ($workers as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Concurrent worker failed: '.$error.$output);
        }
        if ($output === '') {
            throw new RuntimeException('Concurrent worker produced no JSON.');
        }
        try {
            $results[] = json_decode(json: $output, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Concurrent worker returned invalid JSON: '.$output, previous: $exception);
        }
    }
    $statuses = array_column($results, 'status');
    sort($statuses);
    if ($statuses !== ['finalized', 'rejected']) {
        throw new RuntimeException('Concurrent finalization must accept exactly one human action.');
    }
    echo json_encode(['database' => $database, 'workers' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    foreach ($workers as [$process]) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
}
