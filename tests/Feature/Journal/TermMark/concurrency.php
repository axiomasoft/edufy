<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\TermMarkFinalizer;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use Tests\Feature\Journal\Marks\JournalFixture;

$root = dirname(__DIR__, 4);
foreach (['APP_ENV' => 'testing', 'DB_DATABASE' => 'edufy_test', 'DB_URL' => '', 'FILESYSTEM_DISK' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
    putenv("{$key}={$value}");
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = $app['db']->connection()->selectOne('SELECT current_database() AS name')->name;
if ($app->environment() !== 'testing' || ! preg_match('/^[a-z0-9_]+_test$/D', $database)) {
    throw new RuntimeException('Concurrent test requires an actual *_test database.');
}
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));

if (($argv[1] ?? '') === 'worker') {
    app(TenantContext::class)->runForSchool(schoolId: $argv[2], operation: function () use ($argv): void {
        try {
            app(TermMarkFinalizer::class)->finalize(studentId: $argv[3], termId: $argv[4], classSubjectIds: [$argv[6]], actorId: $argv[5], confirmed: true);
            echo json_encode(['status' => 'finalized'], JSON_THROW_ON_ERROR).PHP_EOL;
        } catch (Throwable) {
            echo json_encode(['status' => 'rejected'], JSON_THROW_ON_ERROR).PHP_EOL;
        }
    });

    exit(0);
}

app(TenantContext::class)->runPlatform(operation: function (): void {
    app(SetScopeLevelsSeeder::class)->run();
    app(SchoolOrgScopeLevelsSeeder::class)->run();
    foreach ([
        ['jrn.term_mark_finalization_mode', 'enum', 'teacher_confirm', ['enum' => ['teacher_confirm', 'auto_publish']]],
        ['jrn.retake_counting_rule', 'enum', 'latest_attempt', ['enum' => ['latest_attempt', 'best_attempt', 'average_attempts']]],
        ['jrn.term_calculation_weighting', 'enum', 'mark_and_category_weight', ['enum' => ['mark_and_category_weight', 'category_weight_only', 'simple_average']]],
        ['jrn.grade_rounding_mode', 'enum', 'round_half_up', ['enum' => ['round_half_up', 'round_half_even', 'truncate']]],
        ['jrn.pass_fail_term_rule', 'enum', 'all_pass_required', ['enum' => ['all_pass_required', 'majority_pass']]],
    ] as [$key, $type, $default, $constraints]) {
        SetDefinition::query()->firstOrCreate(['key' => $key], ['category' => 'journal', 'value_type' => $type, 'default_value' => $default, 'constraints' => $constraints, 'scope_levels' => ['school'], 'description' => 'Конкурентная фикстура P4.6', 'is_active' => true]);
    }
});

$fixture = JournalFixture::make();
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
