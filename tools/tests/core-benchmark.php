<?php

declare(strict_types=1);

namespace EdufyTools\CoreBenchmark;

use RuntimeException;

use function EdufyTools\CalendarPlan\usesSchoolInitPlan;

require __DIR__.'/../bin/lib/core-benchmark.php';

function expectFailure(callable $action, string $message): void
{
    try {
        $action();
    } catch (RuntimeException) {
        return;
    }

    throw new RuntimeException($message);
}

$scenarios = loadScenarioManifest(root().'/'.MANIFEST);
requireCondition(array_keys($scenarios) === SCENARIOS, 'Unexpected scenario IDs or order');
requireCondition(array_column($scenarios, 'seed') === range(1001, 1008), 'Unexpected default seeds');
$index = ['Actual Rows' => 1.0, 'Index Name' => 'org_calendar_days_school_id_index',
    'Index Cond' => '(school_id = (InitPlan expr_1).col1)', 'Plans' => [
        ['Parent Relationship' => 'InitPlan', 'Subplan Name' => 'InitPlan expr_1', 'Actual Loops' => 1],
    ]];
requireCondition(usesSchoolInitPlan($index), 'Calendar index did not recognize the PostgreSQL 19 InitPlan output');
$index['Plans'][0]['Actual Loops'] = 2;
requireCondition(! usesSchoolInitPlan($index), 'A repeated InitPlan passed the calendar index check');
$index['Plans'][0]['Actual Loops'] = 1;
$index['Plans'][0]['Subplan Name'] = 'InitPlan expr_2';
requireCondition(! usesSchoolInitPlan($index), 'An unrelated InitPlan passed the calendar index check');
$bad = readJson(root().'/'.MANIFEST);
$bad['scenarios'][0]['thresholds'][0]['op'] = '!=';
temporary(static function (string $dir) use ($bad): void {
    writeJson($dir.'/invalid.json', $bad);
    expectFailure(static fn () => loadScenarioManifest($dir.'/invalid.json'), 'Manifest accepted an unsupported operator');
});

requireCondition(computePercentiles([50, 10, 30, 20, 40]) === [
    'p50' => 30.0, 'p95' => 48.0, 'p99' => 49.6, 'min' => 10.0, 'max' => 50.0, 'mean' => 30.0,
], 'Incorrect linear interpolation');
expectFailure(static fn () => computePercentiles([]), 'Empty sample did not fail');
$first = createDeterministicRandomizer(1001);
$second = createDeterministicRandomizer(1001);
requireCondition($first->getBytes(2048) === $second->getBytes(2048) && $first->getInt(0, 9999) === $second->getInt(0, 9999),
    'Seed did not reproduce the same stream');
echo "PASS manifest, interpolation, empty samples and deterministic RNG\n";

$id = 'agent_context_lookup';
$spec = $scenarios[$id];
$fixture = static fn (string $id, array $spec, array $iteration): array => [
    'latency_ms' => ['cold' => 99, 'warmup' => 5000, 'warm' => 20][$iteration['phase']],
    'metrics' => ['reduction_pct' => 80, 'progressive_l1_l2_bytes' => 10000],
];
$options = ['iterations' => 2, 'warmup' => 1, 'seed' => 42];
$result = runScenario($id, $spec, $options, $fixture);
requireCondition($result['status'] === 'pass' && $result['seed'] === 42
    && $result['cold']['latency_ms']['p95'] === 99.0 && $result['warm']['latency_ms']['p95'] === 20.0
    && $result['cold']['successful_iterations'] === 1 && $result['warm']['successful_iterations'] === 2
    && $result['warmup_iterations'] === 1, 'Cold, warm or warmup accounting is incorrect');
$indices = [];
runScenario($id, ['cold_iterations' => 2] + $spec, ['warmup' => 3] + $options,
    static function (string $id, array $spec, array $iteration) use ($fixture, &$indices): array {
        $indices[$iteration['phase']][] = $iteration['iteration'];

        return $fixture($id, $spec, $iteration);
    });
requireCondition($indices === ['cold' => [0, 1], 'warmup' => [0, 1, 2], 'warm' => [0, 1]],
    'Iteration indices must restart at zero for each phase');
foreach (['cold', 'warmup', 'warm'] as $phase) {
    $failed = runScenario($id, $spec, $options, static fn (...$args) => $args[2]['phase'] === $phase && $args[2]['iteration'] === 0
        ? ['exit_code' => 9, ...$fixture(...$args)]
        : $fixture(...$args));
    requireCondition($failed['status'] === 'fail' && statusCode($failed['status']) === 1 && $failed['failed_iterations'] === 1
        && $failed['errors'][0]['phase'] === $phase, "A {$phase} failure was hidden");
}
$missing = runScenario($id, $spec, $options, static fn () => throw new EnvironmentUnavailableException('fixture'));
requireCondition($missing['status'] === 'unavailable' && statusCode($missing['status']) === 2
    && $missing['unavailable_iterations'] === 1 && $missing['cold']['latency_ms'] === null, 'Missing environment produced a successful sample');
$badMetric = runScenario($id, $spec, $options, static fn () => ['latency_ms' => 1, 'metrics' => []]);
requireCondition($badMetric['status'] === 'fail' && $badMetric['failed_iterations'] === 0, 'Missing threshold metric passed');
echo "PASS phase isolation, failure propagation, dependency status and threshold enforcement\n";

$allocation = 96 * 1024 * 1024;
checkedCommand([PHP_BINARY, '-d', 'memory_limit=-1', '-r', 'echo strlen(str_repeat("x", (int) $argv[1]));', (string) $allocation]);
$childPeak = readChildPeakRssBytes();
requireCondition($childPeak >= $allocation, 'RSS measurement missed a completed child process');
$isolated = runScenario($id, $spec, ['iterations' => 1, 'warmup' => 1]);
requireCondition(isset($isolated['metrics']['peak_php_rss_bytes']) && $isolated['warm']['successful_iterations'] === 1
    && $isolated['metrics']['peak_php_rss_bytes'] < $childPeak, 'Scenario RSS inherited an earlier process peak');
echo "PASS child RSS accounting and scenario isolation\n";

temporary(static function (string $directory) use ($scenarios): void {
    $cli = [PHP_BINARY, root().'/tools/bin/core-benchmark'];
    $listing = checkedCommand([...$cli, 'list']);
    foreach (array_keys($scenarios) as $id) {
        requireCondition(str_contains($listing, $id), "CLI omitted {$id}");
    }
    [$code] = command([...$cli, 'run', '--all', '--iterations=0']);
    requireCondition($code === 1, 'Invalid CLI input did not exit 1');
    $context = $directory.'/bm.json';
    $storage = $directory.'/bm-init.json';
    foreach ([
        ['agent_context_lookup', 5, $context],
        ['storage_init_parallel', 2, $storage],
    ] as [$id, $iterations, $path]) {
        $printed = checkedCommand([...$cli, 'run', '--scenario='.$id, '--iterations='.$iterations, '--out='.$path]);
        $report = readJson($path);
        $result = $report['scenarios'][$id];
        requireCondition($report['schema_version'] === REPORT_SCHEMA && $report['summary']['passed'] === 1
            && $result['status'] === 'pass' && $result['warm']['iterations'] === $iterations
            && $result['failed_iterations'] === 0 && $printed === file_get_contents($path), "Invalid report for {$id}");
        if ($id === 'agent_context_lookup') {
            requireCondition($result['metrics']['reduction_pct'] >= 75 && $result['metrics']['progressive_l1_l2_bytes'] <= 16896
                && $result['warm']['latency_ms']['p95'] < 300, 'Context thresholds did not pass');
        } else {
            requireCondition($result['metrics']['idempotent_rerun_ok'] === true
                && $result['metrics']['parallel_4_ms'] < $result['metrics']['serial_1_ms'], 'Storage thresholds did not pass');
        }
    }
    $diffPath = $directory.'/diff/diff.json';
    checkedCommand([...$cli, 'compare', $context, $storage, '--out='.$diffPath]);
    $diff = readJson($diffPath);
    requireCondition($diff['kind'] === 'comparison' && $diff['status'] === 'pass' && $diff['scenarios'] === []
        && $diff['baseline_only'] === ['agent_context_lookup'] && $diff['candidate_only'] === ['storage_init_parallel'],
        'Invalid comparison of disjoint scenario sets');
    $report = readJson($context);
    $candidate = $report;
    $candidate['scenarios']['agent_context_lookup']['warm']['latency_ms']['p95'] += 2;
    $result = ((array) compareReports($report, $candidate)['scenarios'])['agent_context_lookup'];
    requireCondition($result['regression_status'] === 'regression' && $result['warm']['latency_ms']['p95']['delta_ms'] === 2.0
        && $result['cold']['latency_ms']['p99']['delta_ms'] === 0.0, 'Invalid comparison of common scenario');
});
echo "PASS live list, context, storage and report comparisons\n";
