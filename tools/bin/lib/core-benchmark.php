<?php

declare(strict_types=1);

namespace EdufyTools\CoreBenchmark;

use AiCore\Application\Run\RunRequestObservations;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\FencedConsumer;
use Edufy\Runtime\Database\Tenancy\TenantSqlTransaction;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Deadline;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;
use Edufy\Wire\WireException;
use Files\Infrastructure\Storage\FilesDisk;
use Identity\Presentation\Http\PrivateDocumentation;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use PDO;
use PDOException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Throwable;

const SCENARIOS = [
    'wire_duplicate_contention', 'ai_runs_request_budget', 'delivery_gap_throughput', 'rls_calendar_reader',
    'files_streaming_download', 'identity_docs_accel', 'agent_context_lookup', 'storage_init_parallel',
];
const REPORT_SCHEMA = 'edufy.core-benchmark.v1';
const MANIFEST = 'architecture/manifests/core-benchmark-scenarios.json';

final class EnvironmentUnavailableException extends RuntimeException {}

function root(): string
{
    return dirname(__DIR__, 3);
}

function requireCondition(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function readJson(string $path): array
{
    $contents = @file_get_contents($path);
    requireCondition($contents !== false, "Cannot read {$path}");
    $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    requireCondition(is_array($data), "Expected JSON object in {$path}");

    return $data;
}

function loadScenarioManifest(string $path): array
{
    $manifest = readJson($path);
    requireCondition(($manifest['schema_version'] ?? null) === 'edufy.core-benchmark-scenarios.v1'
        && is_array($manifest['scenarios'] ?? null) && count($manifest['scenarios']) === count(SCENARIOS), 'Invalid scenario catalog');
    $scenarios = [];
    foreach ($manifest['scenarios'] as $spec) {
        $id = $spec['id'] ?? null;
        requireCondition(in_array($id, SCENARIOS, true) && ! isset($scenarios[$id]), 'Invalid or duplicate scenario ID');
        requireCondition(is_string($spec['description'] ?? null) && $spec['description'] !== ''
            && in_array($spec['requires'] ?? null, [['php'], ['pgsql']], true), "Invalid dependencies or description for {$id}");
        foreach (['seed' => 0, 'cold_iterations' => 1, 'warm_iterations' => 1] as $key => $minimum) {
            requireCondition(is_int($spec[$key] ?? null) && $spec[$key] >= $minimum, "Invalid {$key} for {$id}");
        }
        requireCondition(is_array($spec['thresholds'] ?? null) && $spec['thresholds'] !== [], "Missing thresholds for {$id}");
        foreach ($spec['thresholds'] as $rule) {
            $target = $rule['target'] ?? null;
            $reference = $rule['target_metric'] ?? null;
            requireCondition(is_string($rule['metric'] ?? null) && $rule['metric'] !== ''
                && in_array($rule['op'] ?? null, ['<', '<=', '==', '>=', '>'], true)
                && (is_int($target) || is_float($target) || is_bool($target)
                    || ($target === null && is_string($reference) && str_starts_with($reference, 'metrics.')))
                && ! ($target !== null && $reference !== null), "Invalid threshold for {$id}");
        }
        $scenarios[$id] = $spec;
    }

    return $scenarios;
}

function computePercentiles(array $samples): array
{
    requireCondition($samples !== [], 'Cannot compute percentiles without samples');
    foreach ($samples as $sample) {
        requireCondition((is_int($sample) || is_float($sample)) && is_finite($sample), 'Invalid numeric sample');
    }
    sort($samples, SORT_NUMERIC);
    $last = count($samples) - 1;
    $result = [];
    foreach (['p50' => .50, 'p95' => .95, 'p99' => .99] as $key => $fraction) {
        $index = $fraction * $last;
        $lower = (int) floor($index);
        $upper = (int) ceil($index);
        $result[$key] = round($samples[$lower] + ($index - $lower) * ($samples[$upper] - $samples[$lower]), 3);
    }

    return $result + ['min' => round($samples[0], 3), 'max' => round($samples[$last], 3), 'mean' => round(array_sum($samples) / count($samples), 3)];
}

function createDeterministicRandomizer(int $seed): Randomizer
{
    return new Randomizer(new Mt19937($seed));
}

function procValue(string $path, string $pattern): ?string
{
    return preg_match($pattern, (string) @file_get_contents($path), $match) ? trim($match[1]) : null;
}

function readPeakRssBytes(?int $pid = null): int
{
    $value = procValue('/proc/'.($pid ?? 'self').'/status', '/^VmHWM:\s+(\d+) kB/m');

    return $value === null ? memory_get_peak_usage(true) : (int) $value * 1024;
}

function readChildPeakRssBytes(): int
{
    $usage = getrusage(1);

    return ($usage['ru_maxrss'] ?? 0) * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024);
}

function startCommand(array $args, ?array $env = null): array
{
    $errors = tmpfile();
    requireCondition($errors !== false, 'Cannot create process error log');
    $process = @proc_open($args, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errors], $pipes, root(), $env);
    if (! is_resource($process)) {
        fclose($errors);

        return [null, $args[0]];
    }

    return [$process, $pipes[1], $errors];
}

function finishCommand(array $running): array
{
    if ($running[0] === null) {
        return [127, '', 'Cannot start '.$running[1]];
    }
    [$process, $stdout, $errors] = $running;
    try {
        $output = stream_get_contents($stdout);
        fclose($stdout);
        $code = proc_close($process);
        rewind($errors);

        return [$code, $output, trim((string) stream_get_contents($errors))];
    } finally {
        fclose($errors);
    }
}

function command(array $args, ?array $env = null): array
{
    return finishCommand(startCommand($args, $env));
}

function checkedCommand(array $args, ?array $env = null): string
{
    [$code, $output, $error] = command($args, $env);
    requireCondition($code === 0, implode(' ', $args).' exited '.$code.': '.trim($error.' '.$output));

    return $output;
}

function collectEnvironmentMetadata(string $root): array
{
    $compose = file_get_contents($root.'/compose.yaml');
    $dockerfile = file_get_contents($root.'/docker/php/Dockerfile');
    requireCondition(preg_match('/^  pgsql:\n    image: (\S+)$/m', $compose, $postgres) === 1
        && preg_match('/^  redis:\n    image: (\S+)$/m', $compose, $redis) === 1
        && preg_match('/^FROM (\S+) AS runtime$/m', $dockerfile, $php) === 1, 'Cannot read workspace image pins');
    $cpu = (string) @file_get_contents('/proc/cpuinfo');
    $version = static function (array $args): ?string {
        [$code, $stdout] = command($args);

        return $code === 0 && trim($stdout) !== '' ? trim($stdout) : null;
    };

    return [
        'hostname' => getenv('EDUFY_BENCHMARK_REDACT_HOST') === '1' ? 'redacted' : gethostname(),
        'os' => php_uname('s').' '.php_uname('r').' '.php_uname('m'),
        'cpu_model' => procValue('/proc/cpuinfo', '/^(?:model name|Hardware)\s*:\s*(.+)$/m'),
        'cpu_cores' => preg_match_all('/^processor\s*:/m', $cpu) ?: null,
        'memory_total_mib' => (int) procValue('/proc/meminfo', '/^MemTotal:\s+(\d+) kB/m') >> 10,
        'php_version' => PHP_VERSION,
        'docker_version' => getenv('EDUFY_BENCHMARK_DOCKER_VERSION') ?: $version(['docker', '--version']),
        'compose_version' => getenv('EDUFY_BENCHMARK_COMPOSE_VERSION') ?: $version(['docker', 'compose', 'version', '--short']),
        'images' => [
            'postgres' => $postgres[1],
            'redis' => $redis[1],
            'php_base' => $php[1],
        ],
        'git_commit' => $version(['git', '-c', 'safe.directory='.$root, '-C', $root, 'rev-parse', 'HEAD']),
        'dirty_tree' => checkedCommand(['git', '-c', 'safe.directory='.$root, '-C', $root, 'status', '--porcelain']) !== '',
    ];
}

function elapsed(int $start): float
{
    return (hrtime(true) - $start) / 1_000_000;
}

function temporary(callable $action): mixed
{
    $directory = tempnam(sys_get_temp_dir(), 'core-benchmark-');
    requireCondition($directory !== false && unlink($directory) && mkdir($directory, 0700), 'Cannot create benchmark directory');
    try {
        return $action($directory);
    } finally {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry->isDir() && ! $entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}

function metricAt(array $data, string $path): mixed
{
    foreach (explode('.', $path) as $key) {
        $data = is_array($data) ? ($data[$key] ?? null) : null;
    }

    return $data;
}

function assessThresholds(array $result, array $rules): array
{
    return array_map(static function (array $rule) use ($result): array {
        $actual = metricAt($result, $rule['metric']);
        $target = $rule['target'] ?? metricAt($result, $rule['target_metric']);
        $numeric = (is_int($actual) || is_float($actual)) && (is_int($target) || is_float($target));
        $passed = match ($rule['op']) {
            '==' => $actual !== null && $actual === $target,
            '<' => $numeric && $actual < $target,
            '<=' => $numeric && $actual <= $target,
            '>=' => $numeric && $actual >= $target,
            '>' => $numeric && $actual > $target,
        };

        return $rule + [
            'name' => $rule['metric'].' '.$rule['op'].' '.($rule['target_metric'] ?? json_encode($target)),
            'actual' => $actual,
            'target' => $target,
            'passed' => $passed,
        ];
    }, $rules);
}

function summarizePhase(array $samples, int $iterations): array
{
    $latencies = array_column($samples, 'latency_ms');
    $phase = [
        'iterations' => $iterations,
        'successful_iterations' => count($latencies),
        'latency_ms' => $latencies === [] ? null : computePercentiles($latencies),
    ];
    if ($samples !== [] && isset($samples[0]['metrics']['rls_off_ms'])) {
        $phase['rls_off_latency_ms'] = computePercentiles(array_column(array_column($samples, 'metrics'), 'rls_off_ms'));
        $phase['overhead_ms'] = round($phase['latency_ms']['p95'] - $phase['rls_off_latency_ms']['p95'], 3);
        $phase['overhead_pct'] = round(100 * $phase['overhead_ms'] / max(.001, $phase['rls_off_latency_ms']['p95']), 3);
    }

    return $phase;
}

function summarizeMetrics(array $samples, array $rules): array
{
    if ($samples === []) {
        return [];
    }
    $series = array_column($samples, 'metrics');
    $metrics = [];
    $operators = array_column($rules, 'op', 'metric');
    foreach ($series[0] as $key => $first) {
        $values = array_column($series, $key);
        $operator = $operators['metrics.'.$key] ?? null;
        $metrics[$key] = match (true) {
            is_bool($first) => ! in_array(false, $values, true),
            is_string($first) => count(array_unique($values)) === 1 ? $first : 'mixed',
            $operator === '>=' || $operator === '>' => min($values),
            $key === 'db_queries' => round(array_sum($values) / count($values), 3),
            default => max($values),
        };
        if (isset($operators['metrics.'.$key]) && $operator === '==' && ! is_bool($first)
            && count(array_unique($values)) > 1) {
            $metrics[$key] = null;
        }
    }
    $metrics['db_queries_avg'] = $metrics['db_queries'];
    $metrics['pg_connections_peak'] = $metrics['pg_connections'];

    return $metrics;
}

function runScenario(string $id, array $spec, array $options = [], ?callable $executor = null): array
{
    if ($executor === null) {
        return runBenchmarkWorker('_scenario', $id, $spec, $options);
    }

    $spec['seed'] = $options['seed'] ?? $spec['seed'];
    $counts = [
        'cold' => $spec['cold_iterations'],
        'warmup' => $options['warmup'] ?? 0,
        'warm' => $options['iterations'] ?? $spec['warm_iterations'],
    ];
    $samples = ['cold' => [], 'warm' => []];
    $errors = [];
    $unavailable = 0;
    $failed = 0;
    foreach ($counts as $phase => $count) {
        for ($index = 0; $index < $count; $index++) {
            try {
                $sample = $executor($id, $spec, ['phase' => $phase, 'iteration' => $index]);
                $exitCode = $sample['exit_code'] ?? 0;
                if ($exitCode !== 0) {
                    $errors[] = ['phase' => $phase, 'iteration' => $index + 1, 'exit_code' => $exitCode, 'message' => 'Iteration process failed'];
                    $failed++;

                    continue;
                }
                requireCondition(is_numeric($sample['latency_ms'] ?? null) && is_finite((float) $sample['latency_ms'])
                    && $sample['latency_ms'] >= 0 && is_array($sample['metrics'] ?? null), 'Incomplete iteration measurement');
                $sample['latency_ms'] = (float) $sample['latency_ms'];
                $sample['metrics'] += ['db_queries' => 0, 'pg_connections' => 0, 'peak_php_rss_bytes' => readPeakRssBytes()];
                if ($phase !== 'warmup') {
                    $samples[$phase][] = $sample;
                }
            } catch (EnvironmentUnavailableException $error) {
                $errors[] = ['phase' => $phase, 'iteration' => $index + 1, 'exit_code' => 2, 'message' => $error->getMessage()];
                $unavailable++;
                break 2;
            } catch (Throwable $error) {
                $errors[] = ['phase' => $phase, 'iteration' => $index + 1, 'exit_code' => 1, 'message' => $error->getMessage()];
                $failed++;
            }
        }
    }

    $result = [
        'seed' => $spec['seed'],
        'cold' => summarizePhase($samples['cold'], $counts['cold']),
        'warm' => summarizePhase($samples['warm'], $counts['warm']),
        'warmup_iterations' => $counts['warmup'],
        'failed_iterations' => $failed,
        'unavailable_iterations' => $unavailable,
        'errors' => $errors,
        'metrics' => summarizeMetrics([...$samples['cold'], ...$samples['warm']], $spec['thresholds']),
    ];
    if (isset($result['warm']['overhead_ms'])) {
        $result['metrics']['overhead_ms'] = $result['warm']['overhead_ms'];
        $result['metrics']['overhead_pct'] = $result['warm']['overhead_pct'];
        $result['metrics']['rls_overhead_ok'] = $result['warm']['overhead_ms'] < 1.0 || $result['warm']['overhead_pct'] < 5.0;
    }
    $result['thresholds'] = assessThresholds($result, $spec['thresholds']);
    // Compare paired runs as well as the aggregate serial and parallel measurements.
    foreach ($result['thresholds'] as $index => &$threshold) {
        if (! isset($threshold['target_metric'])) {
            continue;
        }
        foreach ([...$samples['cold'], ...$samples['warm']] as $sample) {
            $paired = assessThresholds($sample, [$spec['thresholds'][$index]])[0];
            $threshold['passed'] = $threshold['passed'] && $paired['passed'];
        }
    }
    unset($threshold);
    $result['status'] = match (true) {
        $failed > 0 => 'fail',
        $unavailable > 0 => 'unavailable',
        in_array(false, array_column($result['thresholds'], 'passed'), true) => 'fail',
        default => 'pass',
    };

    return $result;
}

function executeIteration(string $id, array $spec, array $options): array
{
    // Streaming needs a fresh high-water mark for each delta RSS measurement.
    return $options['phase'] === 'cold' || $id === 'files_streaming_download'
        ? runBenchmarkWorker('_worker', $id, $spec, $options)
        : executeScenario($id, $spec, $options);
}

function runBenchmarkWorker(string $action, string $id, array $spec, array $options): array
{
    [$code, $output, $error] = command([PHP_BINARY, '-d', 'opcache.enable_cli=0', root().'/tools/bin/core-benchmark',
        $action, json_encode([$id, $spec, $options], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
    if ($code === 2) {
        throw new EnvironmentUnavailableException($error);
    }
    requireCondition($code === 0, "Worker exited {$code}: {$error} {$output}");

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function reportStatus(array $scenarios): string
{
    $statuses = array_column($scenarios, 'status');

    return match (true) {
        in_array('fail', $statuses, true) => 'fail',
        in_array('unavailable', $statuses, true) => 'unavailable',
        default => 'pass',
    };
}

function statusCode(string $status): int
{
    return match ($status) {
        'pass' => 0,
        'fail' => 1,
        'unavailable' => 2,
    };
}

function runReport(array $scenarios, array $options): array
{
    $env = collectEnvironmentMetadata(root());
    $results = [];
    foreach ($scenarios as $id => $spec) {
        try {
            prepareDatabase($id);
            $results[$id] = runScenario($id, $spec, $options);
        } catch (Throwable $error) {
            $results[$id] = runScenario($id, $spec, $options, static fn () => throw $error);
        }
    }
    $counts = array_count_values(array_column($results, 'status'));
    $commit = $env['git_commit'];
    requireCondition(is_string($commit) && preg_match('/^[0-9a-f]{40,64}$/D', $commit) === 1, 'Cannot identify the Git revision');
    $dirty = $env['dirty_tree'];
    unset($env['git_commit'], $env['dirty_tree']);

    return [
        'schema_version' => REPORT_SCHEMA,
        'run_id' => 'bm'.gmdate('YmdHis').'-'.getmypid(),
        'recorded_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        'git_commit' => $commit,
        'dirty_tree' => $dirty,
        'environment' => $env,
        'summary' => [
            'total' => count($results), 'passed' => $counts['pass'] ?? 0, 'failed' => $counts['fail'] ?? 0,
            'unavailable' => $counts['unavailable'] ?? 0, 'status' => reportStatus($results),
        ],
        'scenarios' => $results,
    ];
}

function compareReports(array $baseline, array $candidate): array
{
    foreach ([$baseline, $candidate] as $report) {
        requireCondition(($report['schema_version'] ?? null) === REPORT_SCHEMA
            && is_array($report['scenarios'] ?? null) && $report['scenarios'] !== [], 'Invalid benchmark report');
        foreach ($report['scenarios'] as $id => $scenario) {
            requireCondition(in_array($id, SCENARIOS, true) && is_array($scenario)
                && in_array($scenario['status'] ?? null, ['pass', 'fail', 'unavailable'], true), 'Invalid scenario in report');
            if ($scenario['status'] === 'pass') {
                requireCondition(($scenario['failed_iterations'] ?? 0) === 0 && is_array($scenario['metrics'] ?? null)
                    && is_array($scenario['thresholds'] ?? null) && $scenario['thresholds'] !== []
                    && ! in_array(false, array_map(static fn ($rule): bool => ($rule['passed'] ?? null) === true, $scenario['thresholds']), true),
                    'Passing scenario has failed iterations or missing thresholds');
                foreach (['cold', 'warm'] as $phase) {
                    foreach (['p50', 'p95', 'p99'] as $quantile) {
                        $value = $scenario[$phase]['latency_ms'][$quantile] ?? null;
                        requireCondition((is_int($value) || is_float($value)) && $value >= 0, 'Invalid latency in report');
                    }
                }
            }
        }
    }

    $results = [];
    foreach (array_intersect_key($candidate['scenarios'], $baseline['scenarios']) as $id => $after) {
        $before = $baseline['scenarios'][$id];
        $results[$id] = ['baseline_status' => $before['status'], 'candidate_status' => $after['status'], 'metrics' => []];
        $regression = false;
        foreach (['cold', 'warm'] as $phase) {
            foreach (['p50', 'p95', 'p99'] as $quantile) {
                $old = $before[$phase]['latency_ms'][$quantile] ?? null;
                $new = $after[$phase]['latency_ms'][$quantile] ?? null;
                $diff = numericDelta($old, $new);
                $regression = $regression || ($diff['delta'] ?? 0) > 0;
                $results[$id][$phase]['latency_ms'][$quantile] = [
                    'baseline' => $old, 'candidate' => $new, 'delta_ms' => $diff['delta'], 'delta_pct' => $diff['delta_pct'],
                ];
            }
        }
        $rules = array_column($after['thresholds'] ?? [], 'op', 'metric');
        foreach (array_intersect_key($after['metrics'] ?? [], $before['metrics'] ?? []) as $key => $new) {
            $old = $before['metrics'][$key];
            $delta = numericDelta($old, $new);
            $operator = $rules['metrics.'.$key] ?? null;
            $regression = $regression || match ($operator) {
                '<', '<=' => ($delta['delta'] ?? 0) > 0,
                '>', '>=' => ($delta['delta'] ?? 0) < 0,
                '==' => $old !== $new,
                default => false,
            };
            $results[$id]['metrics'][$key] = ['baseline' => $old, 'candidate' => $new] + $delta;
        }
        $results[$id]['regression_status'] = match (true) {
            $after['status'] === 'fail' => 'regression',
            $after['status'] !== 'pass' || $before['status'] !== 'pass' => 'unavailable',
            $regression => 'regression',
            default => 'no_regression',
        };
    }

    return [
        'schema_version' => REPORT_SCHEMA,
        'kind' => 'comparison',
        'status' => reportStatus([...array_values($baseline['scenarios']), ...array_values($candidate['scenarios'])]),
        'baseline_only' => array_keys(array_diff_key($baseline['scenarios'], $candidate['scenarios'])),
        'candidate_only' => array_keys(array_diff_key($candidate['scenarios'], $baseline['scenarios'])),
        'scenarios' => (object) $results,
    ];
}

function numericDelta(mixed $before, mixed $after): array
{
    if ((! is_int($before) && ! is_float($before)) || (! is_int($after) && ! is_float($after))) {
        return ['delta' => null, 'delta_pct' => null];
    }

    return [
        'delta' => round($after - $before, 3),
        'delta_pct' => $before == 0 ? null : round(100 * ($after - $before) / $before, 3),
    ];
}

function executeScenario(string $id, array $spec, array $options): array
{
    $iteration = $options['iteration'];
    $random = createDeterministicRandomizer(in_array($id, ['files_streaming_download', 'identity_docs_accel'], true)
        ? $spec['seed']
        : $spec['seed'] ^ $iteration);
    $measure = match ($id) {
        'agent_context_lookup' => contextLookup(...),
        'storage_init_parallel' => static fn (string $tmp) => storageInit($tmp, $spec),
        'files_streaming_download' => static fn (string $tmp) => streamFile($tmp, $spec['payload_bytes'], $random),
        'identity_docs_accel' => static fn (string $tmp) => identityDocs($tmp, $random, $iteration),
        'ai_runs_request_budget' => static fn () => aiBudget($random),
        'wire_duplicate_contention' => static fn () => wireContention($spec['seed'], $iteration),
        'delivery_gap_throughput' => static fn () => deliveryGaps($spec['seed'], $iteration),
        'rls_calendar_reader' => static fn () => calendarReader($spec, $random, $iteration),
        default => throw new RuntimeException("Unknown scenario {$id}"),
    };
    $sample = in_array($id, ['agent_context_lookup', 'storage_init_parallel', 'files_streaming_download', 'identity_docs_accel'], true)
        ? temporary($measure)
        : $measure();
    $sample['metrics']['peak_php_rss_bytes'] = max(
        $sample['metrics']['peak_php_rss_bytes'] ?? 0,
        readPeakRssBytes(),
        readChildPeakRssBytes(),
    );

    return $sample;
}

function contextLookup(string $directory): array
{
    $ctx = root().'/tools/bin/ctx';
    $pack = root().'/tools/bin/context-pack';
    $commands = [
        [PHP_BINARY, $ctx, 'locate', 'jrn_marks'],
        [PHP_BINARY, $ctx, 'locate', 'ai.runs.decide'],
        [PHP_BINARY, $ctx, 'slice', 'ai.runs.decide'],
    ];
    // The targets are known in advance. Measure wall time until all three results are available.
    $start = hrtime(true);
    $running = [];
    try {
        foreach ($commands as $args) {
            $running[] = startCommand($args);
        }
    } finally {
        $results = array_map(finishCommand(...), $running);
    }
    $latency = elapsed($start);
    foreach ($results as $index => [$code, $output, $error]) {
        requireCondition($code === 0 && $output !== '', implode(' ', $commands[$index]).' exited '.$code.': '.$error);
    }
    [$locateTable, $locateOperation, $slice] = array_column($results, 1);
    $start = hrtime(true);
    checkedCommand([PHP_BINARY, $pack, 'Journal', '--compact', '--out='.$directory.'/compact']);
    $compactLatency = elapsed($start);
    $start = hrtime(true);
    checkedCommand([PHP_BINARY, $pack, 'Journal', '--out='.$directory.'/full']);
    $fullLatency = elapsed($start);
    $size = static fn (string $path): int => array_sum(array_map('filesize', glob($path.'/*', GLOB_NOSORT)));
    $full = $size($directory.'/full');
    $compact = $size($directory.'/compact');
    $progressive = strlen($locateTable.$locateOperation.$slice);
    requireCondition(min($full, $compact, $progressive) > 0, 'Empty output from context tools');

    return ['latency_ms' => $latency, 'metrics' => [
        'full_context_pack_bytes' => $full, 'compact_context_pack_bytes' => $compact,
        'progressive_l1_l2_bytes' => $progressive, 'slice_bytes' => strlen($slice),
        'reduction_pct' => 100 * (1 - $progressive / $full),
        'compact_reduction_pct' => 100 * (1 - $compact / $full),
        'compact_context_pack_ms' => $compactLatency, 'full_context_pack_ms' => $fullLatency,
    ]];
}

function initStorageBatch(array $directories, int $parallelism): float
{
    $start = hrtime(true);
    foreach (array_chunk($directories, $parallelism) as $batch) {
        $processes = [];
        $errors = tmpfile();
        requireCondition($errors !== false, 'Cannot open storage initializer log');
        $failed = false;
        try {
            foreach ($batch as $directory) {
                $process = proc_open([PHP_BINARY, root().'/docker/php/init-storage.php', $directory],
                    [0 => ['file', '/dev/null', 'r'], 1 => $errors, 2 => $errors], $pipes, root());
                requireCondition(is_resource($process), 'Cannot start storage initializer');
                $processes[] = $process;
            }
        } finally {
            foreach ($processes as $process) {
                $failed = (proc_close($process) !== 0) || $failed;
            }
            rewind($errors);
            $output = stream_get_contents($errors);
            fclose($errors);
        }
        requireCondition(! $failed, 'Storage initializer failed: '.$output);
    }

    return elapsed($start);
}

function storageInit(string $directory, array $spec): array
{
    if (! is_file(root().'/docker/php/init-storage.php')) {
        throw new EnvironmentUnavailableException('Storage initializer is unavailable');
    }
    $serial = $parallel = [];
    for ($i = 0; $i < $spec['services_count']; $i++) {
        $serial[] = $directory.'/serial-'.$i;
        $parallel[] = $directory.'/parallel-'.$i;
        requireCondition(mkdir($serial[$i]) && mkdir($parallel[$i]), 'Cannot create storage fixture');
    }
    $serialMs = initStorageBatch($serial, 1);
    $parallelMs = initStorageBatch($parallel, $spec['parallelism']);
    $sentinels = [];
    foreach ([...$serial, ...$parallel] as $path) {
        $sentinel = $path.'/app/private/benchmark-sentinel';
        requireCondition(file_put_contents($sentinel, $contents = basename($path)) === strlen($contents), 'Cannot write storage sentinel');
        $sentinels[$sentinel] = $contents;
    }
    initStorageBatch([...$serial, ...$parallel], $spec['parallelism']);
    $idempotent = true;
    foreach ($sentinels as $sentinel => $contents) {
        $idempotent = $idempotent && file_get_contents($sentinel) === $contents
            && file_get_contents(dirname($sentinel, 3).'/.edufy-storage-schema-version') === "v1\n";
    }

    return ['latency_ms' => $parallelMs, 'metrics' => [
        'serial_1_ms' => $serialMs, 'parallel_4_ms' => $parallelMs, 'total_wall_ms' => $parallelMs,
        'speedup_ratio' => $serialMs / $parallelMs, 'idempotent_rerun_ok' => $idempotent,
    ]];
}

function serviceAutoload(string $service, array $maps): void
{
    $path = root().'/apps/'.$service.'/vendor/autoload.php';
    if (! is_file($path)) {
        throw new EnvironmentUnavailableException("Composer dependencies for {$service} are unavailable");
    }
    // Register worktree sources separately so mounted Composer mirrors cannot supersede them.
    static $prefixes = [];
    if ($prefixes === []) {
        spl_autoload_register(static function (string $class) use (&$prefixes): void {
            foreach ($prefixes as $prefix => $location) {
                if (str_starts_with($class, $prefix)) {
                    $file = root().'/'.$location.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                    if (is_file($file)) {
                        require $file;

                        return;
                    }
                }
            }
        }, prepend: true);
    }
    $prefixes += $maps;
    static $loaders = [];
    if (! isset($loaders[$service])) {
        $loader = require $path;
        $loader->unregister();
        $loader->register(false);
        $loaders[$service] = $loader;
    }
}

function streamFile(string $directory, int $bytes, Randomizer $random): array
{
    serviceAutoload('files', ['Files\\' => 'modules/files/Files/src']);
    $handle = fopen($directory.'/payload', 'wb');
    requireCondition(is_resource($handle), 'Cannot open stream fixture');
    try {
        for ($remaining = $bytes; $remaining > 0; $remaining -= $length) {
            $length = min(65536, $remaining);
            requireCondition(fwrite($handle, $random->getBytes($length)) === $length, 'Cannot write stream fixture');
        }
    } finally {
        fclose($handle);
    }
    $app = new Application(root().'/apps/files');
    $app->instance('config', new Repository(['files' => ['storage' => [
        'driver' => 'local', 'local_root' => $directory,
    ]]]));
    $app->instance('filesystem', new FilesystemManager($app));
    Facade::clearResolvedInstance('filesystem');
    Facade::setFacadeApplication($app);
    $sink = fopen('/dev/null', 'wb');
    requireCondition(is_resource($sink), 'Cannot open stream sink');
    $disk = new FilesDisk;
    $before = procValue('/proc/self/status', '/^VmRSS:\s+(\d+) kB/m');
    $before = $before === null ? memory_get_usage(true) : (int) $before * 1024;
    $start = hrtime(true);
    try {
        $source = $disk->readStream('payload');
        try {
            requireCondition(stream_copy_to_stream($source, $sink) === $bytes, 'Incomplete stream');
            $latency = elapsed($start);
            $peak = readPeakRssBytes();
        } finally {
            fclose($source);
        }
    } finally {
        fclose($sink);
        Facade::clearResolvedInstance('filesystem');
        Facade::setFacadeApplication(null);
    }

    return ['latency_ms' => $latency, 'metrics' => [
        'payload_bytes' => $bytes, 'peak_php_rss_bytes' => $peak, 'delta_rss_bytes' => max(0, $peak - $before),
    ]];
}

function identityDocs(string $directory, Randomizer $random, int $iteration): array
{
    serviceAutoload('identity', ['Identity\\' => 'modules/identity/Identity/src']);
    $constructor = new \ReflectionMethod(PrivateDocumentation::class, '__construct');
    if ($constructor->getNumberOfParameters() < 2) {
        throw new EnvironmentUnavailableException('Identity documentation acceleration requires T43');
    }

    $types = readJson(root().'/modules/identity/Identity/resources/documentation-mime.json');
    requireCondition(mkdir($directory.'/site'), 'Cannot create documentation fixture');
    $manifest = [];
    for ($i = 0; $i < 50; $i++) {
        $ext = ['.html', '.js', '.css'][$i % 3];
        $contents = bin2hex($random->getBytes(128));
        $name = 'asset-'.$i.$ext;
        requireCondition(file_put_contents($directory.'/site/'.$name, $contents) === strlen($contents), 'Cannot write documentation asset');
        $manifest[$name] = ['mime' => $types[$ext], 'sha256' => hash('sha256', $contents)];
    }
    writeJson($directory.'/manifest.json', $manifest);
    $app = new Application(root().'/apps/identity');
    $app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class,
        new ResponseFactory(new Factory(
            new EngineResolver,
            new FileViewFinder(new Filesystem, []),
            new Dispatcher($app),
        ), new Redirector(new UrlGenerator(
            new RouteCollection, Request::create('/documentation/'),
        ))));
    $docs = new PrivateDocumentation($directory, true);
    $name = array_keys($manifest)[$iteration % count($manifest)];
    $start = hrtime(true);
    $response = $docs->read($name);
    $latency = elapsed($start);
    requireCondition($response->getStatusCode() === 200, 'Documentation asset did not return 200');
    $cache = $response->headers->get('Cache-Control');
    $cacheParts = array_map('trim', explode(',', (string) $cache));
    sort($cacheParts);

    return ['latency_ms' => $latency, 'metrics' => [
        'x_accel_redirect_header_present' => $response->headers->get('X-Accel-Redirect') === '/_internal_docs/'.rawurlencode($name),
        'cache_control' => $cache,
        'cache_control_private_no_store' => $cacheParts === ['no-store', 'private'],
        'body_bytes' => is_string($response->getContent()) ? strlen($response->getContent()) : -1,
    ]];
}

function aiBudget(Randomizer $random): array
{
    serviceAutoload('ai', [
        'AiCore\\' => 'modules/ai/AiCore/src',
        'Edufy\\Wire\\' => 'packages/wire/src',
    ]);
    $budget = RunRequestObservations::SENSITIVE_BUDGET_MS;
    $deadline = Deadline::fromIncomingHeader((string) $budget, $budget);
    $observations = new RunRequestObservations($deadline);
    $calls = [];
    $load = static function (string $owner, int $delay, mixed $result) use ($deadline, &$calls): mixed {
        $remaining = $deadline->outboundBudgetMs(8000);
        requireCondition($remaining !== null, 'Admitted a downstream call after expiry');
        $calls[] = ['owner' => $owner, Deadline::HEADER => $remaining];
        usleep(min($delay, $remaining) * 1000);

        return $result;
    };
    $start = hrtime(true);
    $cutoffs = 0;
    try {
        $observations->rememberConsent('school', 'student', 'ai', static fn () => $load('identity', $random->getInt(5, 20), true));
        $observations->rememberMembership('school', 'actor', static fn () => $load('school', $random->getInt(5, 20), true));
        $observations->rememberEntitlement('school', 'agent', static fn () => $load('commerce', $random->getInt(8050, 8500), true));
        $observations->rememberErasures('school:school', 'student', static fn () => throw new RuntimeException('Expired step reached downstream'));
    } catch (WireException $error) {
        requireCondition($error->error === ErrorCode::Unavailable
            && $deadline->outboundBudgetMs(100) === null && count($calls) === 3, 'Unexpected AI request error');
        $cutoffs++;
    }

    return ['latency_ms' => elapsed($start), 'metrics' => [
        'downstream_http_calls' => $observations->downstreamCallCount(), 'deadline_cutoffs' => $cutoffs,
    ]];
}

function writeJson(string $path, array $document): void
{
    $parent = dirname($path);
    requireCondition(is_dir($parent) || @mkdir($parent, 0775, true) || is_dir($parent), "Cannot create {$parent}");
    $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    requireCondition(file_put_contents($path, $json) === strlen($json), "Cannot write {$path}");
}

function connectPg(?string $database = null, ?string $role = null): PgSession
{
    $host = getenv('PGHOST') ?: getenv('EDUFY_DB_HOST') ?: getenv('DB_HOST');
    if (! $host || ! in_array('pgsql', PDO::getAvailableDrivers(), true)) {
        throw new EnvironmentUnavailableException('PostgreSQL 19 requires pdo_pgsql and PGHOST or DB_HOST');
    }
    $port = getenv('PGPORT') ?: getenv('EDUFY_DB_PORT') ?: getenv('DB_PORT') ?: '5432';
    $database ??= getenv('PGDATABASE') ?: getenv('DB_DATABASE') ?: 'postgres';
    requireCondition(! preg_match('/[;\x00-\x20]/', $host.$database) && ctype_digit($port), 'Invalid PostgreSQL settings');
    $pass = $role === null
        ? (getenv('PGPASSWORD') ?: getenv('EDUFY_DB_ADMIN_PASSWORD') ?: getenv('DB_PASSWORD') ?: null)
        : (getenv('EDUFY_DB_PASSWORD_'.strtoupper($role)) ?: null);
    $user = $role ?? (getenv('PGUSER') ?: getenv('EDUFY_DB_ADMIN_USER') ?: getenv('DB_USERNAME') ?: null);
    try {
        $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$database};connect_timeout=3", $user, $pass);
    } catch (PDOException) {
        throw new EnvironmentUnavailableException("Cannot connect to PostgreSQL database {$database} as ".($role ?? 'configured user'));
    }
    $session = new PgSession($pdo);
    if (intdiv((int) $session->sql('SHOW server_version_num')->fetchColumn(), 10000) !== 19) {
        throw new EnvironmentUnavailableException('PostgreSQL major version 19 is required');
    }

    return $session;
}

final class PgSession
{
    public int $queries = 0;

    public function __construct(public readonly PDO $pdo) {}

    public function sql(string $sql, array $bindings = []): \PDOStatement
    {
        $this->queries++;
        $statement = $this->pdo->prepare($sql);
        $statement->execute($bindings);

        return $statement;
    }

    public function rows(string $sql, array $bindings): array
    {
        return $this->sql($sql, $bindings)->fetchAll(PDO::FETCH_OBJ);
    }

    public function transaction(callable $action): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $action();
            $this->pdo->commit();

            return $result;
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    public function connections(): array
    {
        $row = $this->sql("SELECT count(*) AS total, count(*) FILTER (WHERE state = 'active') AS active
            FROM pg_stat_activity WHERE datname = current_database() AND backend_type = 'client backend'")->fetch(PDO::FETCH_ASSOC);

        return ['pg_connections' => (int) $row['total'], 'pg_active_connections' => (int) $row['active']];
    }
}

function disposableDatabase(): string
{
    $name = getenv('EDUFY_DB_DATABASE');
    if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($name) || ! preg_match('/^edufy_[a-z0-9_]+_test$/D', $name)) {
        throw new EnvironmentUnavailableException('This scenario requires an explicitly disposable Edufy database');
    }

    return $name;
}

function prepareDatabase(string $id): void
{
    if (! in_array($id, ['delivery_gap_throughput', 'rls_calendar_reader'], true)) {
        return;
    }
    $database = disposableDatabase();
    $server = connectPg('postgres');
    $exists = $server->sql('SELECT 1 FROM pg_database WHERE datname = ?', [$database])->fetchColumn() !== false;
    static $bootstrapped = false;
    $cli = root().'/tools/bin/db';
    if (! $exists) {
        if ($database !== 'edufy_'.getenv('TEST_RUN_ID').'_test'
            || (int) $server->sql("SELECT count(*) FROM pg_database WHERE NOT datistemplate AND datname <> 'postgres'")->fetchColumn() !== 0
            || (int) $server->sql("SELECT count(*) FROM pg_roles WHERE rolname NOT LIKE 'pg\_%' AND rolname <> current_user")->fetchColumn() !== 0) {
            throw new EnvironmentUnavailableException('Automatic provisioning requires an empty, run-owned PostgreSQL cluster');
        }
        $roles = json_decode(checkedCommand([PHP_BINARY, $cli, 'roles']), true, flags: JSON_THROW_ON_ERROR)['roles'];
        foreach ($roles as $role) {
            if ($role['login']) {
                putenv('EDUFY_DB_PASSWORD_'.strtoupper($role['role']).'='.bin2hex(random_bytes(18)));
            }
        }
        checkedCommand([PHP_BINARY, $cli, 'provision']);
        $bootstrapped = true;
    }
    $service = $id === 'rls_calendar_reader' ? 'school' : 'notifications';
    $table = $service === 'school' ? 'school.org_calendar_days' : 'notifications.carrier_inbox';
    $db = connectPg($database);
    if ($db->sql('SELECT to_regclass(?)', [$table])->fetchColumn() === null) {
        if (! $bootstrapped) {
            throw new EnvironmentUnavailableException("Apply the {$service} migrations to the disposable database");
        }
        temporary(static function (string $directory) use ($service, $cli): void {
            $env = getenv();
            foreach (['CONFIG', 'SERVICES', 'PACKAGES', 'ROUTES', 'EVENTS'] as $cache) {
                $env["APP_{$cache}_CACHE"] = $directory.'/'.strtolower($cache).'.php';
            }
            checkedCommand([PHP_BINARY, $cli, 'migrate', $service], $env);
        });
    }
    $runtime = connectPg($database, $service.'_runtime');
    if ($id === 'rls_calendar_reader' && $runtime->sql('SELECT row_security_active(?::regclass)', [$table])->fetchColumn() !== true) {
        throw new EnvironmentUnavailableException('Calendar RLS must be active for school_runtime. Apply the SchoolOrg migrations from this checkout to the disposable database.');
    }
    if ($id === 'delivery_gap_throughput') {
        connectPg($database, 'school_runtime');
    }
}

function fixtureUuid(int $seed, string $name): string
{
    // UUIDv5 in the DNS namespace, with a benchmark/seed prefix as part of the name.
    $namespace = hex2bin('6ba7b8109dad11d180b400c04fd430c8');
    $hex = sha1($namespace.'edufy.core-benchmark/'.$seed.'/'.$name);
    $hex[12] = '5';
    $hex[16] = dechex((hexdec($hex[16]) & 3) | 8);

    return implode('-', [substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12)]);
}

function wireAutoload(): void
{
    serviceAutoload('commerce', ['Edufy\\Wire\\' => 'packages/wire/src']);
}

function wireDatabase(): PgSession
{
    // The runner's disposable service database might not be provisioned for this temp-table-only probe.
    $database = getenv('PGDATABASE') ?: (getenv('EDUFY_DB_DISPOSABLE') === '1' ? 'postgres' : null);

    return connectPg($database);
}

function wireRegistry(PgSession $db): PostgresIdempotencyRegistry
{
    return new PostgresIdempotencyRegistry($db->rows(...), $db->pdo->inTransaction(...), $db->transaction(...),
        'benchmark_wire_commands', 'commerce');
}

function holdWireCommand(string $uuid): void
{
    wireAutoload();
    $db = wireDatabase();
    wireRegistry($db)->runCommand('ai', $uuid, static function (): WireResponse {
        fwrite(STDOUT, "locked\n");
        fflush(STDOUT);
        requireCondition(fgets(STDIN) === "release\n", 'Missing lock release signal');

        return new WireResponse(200, []);
    });
    echo $db->queries."\n";
}

function wireContention(int $seed, int $iteration): array
{
    wireAutoload();
    $db = wireDatabase();
    $db->sql("SET lock_timeout = '1s'");
    $db->sql('CREATE TEMP TABLE benchmark_wire_commands (
        caller_service text NOT NULL, operation_id uuid NOT NULL, input_hash text NOT NULL, authorization_binding text NOT NULL,
        http_status integer NOT NULL, response_body jsonb NOT NULL, retain_until timestamptz NOT NULL, created_at timestamptz NOT NULL,
        PRIMARY KEY (caller_service, operation_id))');
    $registry = wireRegistry($db);
    $catalog = new ContractCatalog(root().'/contracts');
    $op = $catalog->operation('commerce.reservations.reserve');
    $envelope = clone $op->examples['request'];
    $envelope->operation_id = fixtureUuid($seed, 'wire/'.$iteration);
    $body = json_encode($envelope, JSON_THROW_ON_ERROR);
    $handlers = new HandlerRegistry($catalog, 'commerce');
    $effects = 0;
    $handlers->bind($op->id, static function () use ($op, &$effects): HandlerResult {
        $effects++;

        return new HandlerResult((array) $op->examples['response']->data);
    }, static fn (): string => 'service:ai');
    $token = hash('sha256', 'benchmark-fixture-token/'.$seed);
    $credentials = new CredentialStore('commerce', [
        ['caller' => 'ai', 'sha256' => hash('sha256', $token), 'operations' => [$op->id]],
    ], production: false);
    $kernel = new WireKernel($catalog, 'commerce', $credentials, $handlers, $registry);
    $post = static fn (): WireResponse => $kernel->handle('POST', $op->path, ['authorization' => 'Bearer '.$token], $body);
    $errors = tmpfile();
    requireCondition(is_resource($errors), 'Cannot create lock-holder log');
    $holder = proc_open([PHP_BINARY, root().'/tools/bin/core-benchmark', '_holder', $envelope->operation_id],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errors], $pipes, root());
    requireCondition(is_resource($holder), 'Cannot start lock holder');
    stream_set_timeout($pipes[1], 10);
    try {
        if (fgets($pipes[1]) !== "locked\n") {
            rewind($errors);
            throw new RuntimeException('Lock holder did not reach the barrier: '.stream_get_contents($errors));
        }
        $connections = $db->connections();
        $start = hrtime(true);
        $busy = $post();
        $latency = elapsed($start);
        $busyWrites = (int) $db->sql('SELECT count(*) FROM benchmark_wire_commands')->fetchColumn();
        requireCondition($busy->status === 409 && ($busy->body['code'] ?? null) === 'conflict'
            && ($busy->body['details'][0]['reason'] ?? null) === 'command_in_progress' && $effects === 0,
            'Contended command did not return 409 command_in_progress without effects');
    } finally {
        @fwrite($pipes[0], "release\n");
        fclose($pipes[0]);
        $holderQueries = fgets($pipes[1]);
        if (stream_get_meta_data($pipes[1])['timed_out']) {
            proc_terminate($holder);
        }
        fclose($pipes[1]);
        $code = proc_close($holder);
        rewind($errors);
        $diagnostic = stream_get_contents($errors);
        fclose($errors);
    }
    requireCondition($code === 0 && ctype_digit(trim((string) $holderQueries)), 'Lock holder failed: '.$diagnostic);
    $first = $post();
    $replay = $post();
    requireCondition($first->status === 200 && $replay->body == $first->body && $effects === 1
        && ($replay->headers['Edufy-Idempotent-Replay'] ?? null) === 'true', 'Recovered command did not replay the original effect');

    return ['latency_ms' => $latency, 'metrics' => $connections + [
        'db_queries' => $db->queries + (int) $holderQueries, 'busy_status' => $busy->status,
        'terminal_busy_writes' => $busyWrites, 'replay_status' => $replay->status,
    ]];
}

function deliveryGaps(int $seed, int $iteration): array
{
    $database = disposableDatabase();
    $admin = connectPg($database);
    $school = connectPg($database, 'school_runtime');
    $notify = connectPg($database, 'notifications_runtime');
    $fixture = str_replace('-', '', fixtureUuid($seed, 'gap/'.$iteration));
    $key = 'notify.benchmark_'.$fixture;
    $name = 'journal.benchmark_'.$fixture;
    $admin->sql("SET lock_timeout = '5s'");
    $admin->sql('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    require_once root().'/packages/outbox/src/FencedConsumer.php';
    $consumer = new FencedConsumer($notify->rows(...), $notify->transaction(...));
    $random = createDeterministicRandomizer($seed);
    // The product samples PostgreSQL random() for Equal Jitter. Seed that session too.
    $notify->sql('SELECT setseed(?)', [$random->getInt(0, 1000000) / 1000000]);
    $ids = [];
    for ($revision = 1; $revision <= 51; $revision++) {
        $ids[$revision] = fixtureUuid($seed, "gap/{$iteration}/{$revision}");
    }
    $publish = static function (int $revision) use ($school, $ids, $name, $key): void {
        requireCondition($school->sql(<<<'SQL'
            SELECT integration.appendevt('journal', ?::uuid, ?, 1, ARRAY[?]::text[], '{}'::jsonb,
                ?, ?, clock_timestamp(), 'system', NULL, NULL, true)
            SQL, [$ids[$revision], $name, $key, $name, $revision])->fetchColumn() === true, 'Publication was not inserted');
    };
    $ready = static fn (int $revision) => $admin->sql(
        'UPDATE integration.deliveries SET available_at = clock_timestamp() WHERE event_id = ? AND consumer_key = ?',
        [$ids[$revision], $key],
    );
    $applied = [];
    $apply = static function () use ($consumer, $key, $name, &$applied): string {
        return $consumer->consume($key, static fn (string $event, int $version): bool => $event === $name && $version === 1,
            static function (object $event) use (&$applied): void {
                $applied[] = $event->event_id;
            });
    };
    $bounds = true;
    try {
        $notify->sql('SELECT integration.regconsumer(?)', [$key]);
        for ($revision = 2; $revision <= 51; $revision++) {
            $publish($revision);
        }
        $admin->sql("UPDATE integration.deliveries SET available_at = 'infinity' WHERE consumer_key = ?", [$key]);
        $clock = static fn (): float => (float) $admin->sql('SELECT EXTRACT(EPOCH FROM clock_timestamp())')->fetchColumn();
        $start = hrtime(true);
        for ($revision = 2; $revision <= 51; $revision++) {
            $ready($revision);
            $before = $clock();
            requireCondition($apply() === 'gap', "Expected a gap for revision {$revision}");
            $after = $clock();
            $row = $admin->sql(<<<'SQL'
                SELECT state, disposition, attempts, out_of_order_deferrals, lease_token, lease_expires_at,
                   EXTRACT(EPOCH FROM available_at) AS available_epoch
                FROM integration.deliveries WHERE event_id = ? AND consumer_key = ?
                SQL, [$ids[$revision], $key])->fetchObject();
            requireCondition($row !== false && $row->state === 'pending' && $row->disposition === 'out_of_order'
                && (int) $row->attempts === 0 && (int) $row->out_of_order_deferrals === 1
                && $row->lease_token === null && $row->lease_expires_at === null, 'Gap consumed an attempt or retained a lease');
            $bounds = $bounds && $row->available_epoch >= $before + .5 && $row->available_epoch <= $after + 1.0;
            $admin->sql("UPDATE integration.deliveries SET available_at = 'infinity' WHERE event_id = ? AND consumer_key = ?", [$ids[$revision], $key]);
        }
        $publish(1);
        for ($revision = 1; $revision <= 51; $revision++) {
            $ready($revision);
            requireCondition($apply() === 'applied', "Expected ordered recovery for revision {$revision}");
        }
        $latency = elapsed($start);
        requireCondition($applied === array_values($ids), 'Gap recovery changed delivery order or repeated an effect');
        $totals = $admin->sql(<<<'SQL'
            SELECT count(*) FILTER (WHERE state = 'dead') AS dead, sum(out_of_order_deferrals) AS deferrals,
                count(*) FILTER (WHERE state = 'completed') AS completed
            FROM integration.deliveries WHERE consumer_key = ?
            SQL, [$key])->fetchObject();
        requireCondition((int) $totals->completed === 51, 'Delivery recovery left unfinished revisions');
        $connections = $admin->connections();

        return ['latency_ms' => $latency, 'metrics' => $connections + [
            'db_queries' => $admin->queries + $school->queries + $notify->queries,
            'dead_letter_count' => (int) $totals->dead, 'equal_jitter_bounds_ok' => $bounds,
            'out_of_order_deferrals_total' => (int) $totals->deferrals, 'ordered_recovery_count' => count($applied),
            'recovered_deliveries_per_second' => count($applied) * 1000 / $latency,
        ]];
    } finally {
        $admin->transaction(static function () use ($admin, $key, $name): void {
            foreach (['notifications.carrier_inbox', 'integration.deliveries', 'integration.cursors', 'integration.consumers'] as $table) {
                $admin->sql("DELETE FROM {$table} WHERE consumer_key = ?", [$key]);
            }
            foreach (['publications', 'catalog'] as $table) {
                $admin->sql("DELETE FROM integration.{$table} WHERE producer = 'journal' AND name = ?", [$name]);
            }
        });
    }
}

function explainNodes(array $node): \Generator
{
    yield $node;
    foreach ($node['Plans'] ?? [] as $child) {
        yield from explainNodes($child);
    }
}

function calendarReader(array $spec, Randomizer $random, int $iteration): array
{
    serviceAutoload('school', [
        'Edufy\\Kernel\\' => 'packages/kernel/src',
        'Edufy\\Runtime\\' => 'packages/runtime/src',
    ]);
    $database = disposableDatabase();
    $admin = connectPg($database);
    requireCondition($admin->sql("SELECT row_security_active('school.org_calendar_days'::regclass)")->fetchColumn() === false,
        'Calendar baseline connection must bypass RLS');
    $admin->sql('SET search_path TO school');
    $seed = $spec['seed'];
    $days = $spec['dataset']['days_per_school'];
    $schools = [];
    for ($i = 0; $i < $spec['dataset']['schools']; $i++) {
        $schools[] = fixtureUuid($seed, "calendar/{$i}");
    }
    $admin->sql("SET lock_timeout = '5s'");
    $admin->sql('SELECT pg_advisory_lock(hashtextextended(?, 0))', ['core-benchmark/calendar/'.$seed]);
    $admin->transaction(static function () use ($admin, $schools, $days, $seed): void {
        foreach ($schools as $i => $school) {
            $year = fixtureUuid($seed, 'calendar-year/'.$i);
            $admin->sql("INSERT INTO school.org_schools (id, name) VALUES (?, 'Core benchmark')", [$school]);
            $admin->sql("INSERT INTO school.org_academic_years (id, school_id, name, starts_on, ends_on)
                VALUES (?, ?, '2026', '2026-01-01', '2026-12-31')", [$year, $school]);
            $admin->sql("INSERT INTO school.org_calendar_days (id, school_id, academic_year_id, date, day_type)
                SELECT md5(? || n::text)::uuid, ?, ?, DATE '2026-01-01' + n, 'event'
                FROM generate_series(0, ?::integer - 1) n", [$year, $school, $year, $days]);
        }
    });
    $manager = null;
    try {
        $admin->sql('ANALYZE school.org_calendar_days');
        // Compare two fresh read sessions so fixture writes do not prime the baseline's relation cache.
        $baseline = connectPg($database);
        $baseline->sql('SET search_path TO school');
        $runtime = connectPg($database, 'school_runtime');
        $school = $schools[$random->getInt(0, count($schools) - 1)];
        $date = gmdate('Y-m-d', gmmktime(0, 0, 0, 1, 1 + $random->getInt(0, $days - 1), 2026));
        $connector = new ConnectionFactory($app = new Container);
        $app->instance('config', new Repository(['database' => [
            'default' => 'benchmark', 'connections' => ['benchmark' => ['driver' => 'pgsql', 'database' => $database]],
        ]]));
        $manager = new DatabaseManager($app, $connector);
        $connection = $manager->connection();
        $connection->setPdo($runtime->pdo)->setReadPdo($runtime->pdo);
        $connection->enableQueryLog();
        $tenant = new TenantContextResolver;
        $transaction = new TenantSqlTransaction($tenant, $manager);
        $read = 'SELECT id, date, day_type FROM school.org_calendar_days WHERE date = ?';
        [$on, $off, $initPlan] = $tenant->runFor(new TenantKey('school', $school), static function () use (
            $transaction, $runtime, $baseline, $read, $date, $school, $iteration,
        ): array {
            return $transaction->run(static function () use ($runtime, $baseline, $read, $date, $school, $iteration): array {
                $offRead = static function () use ($baseline, $read, $date, $school): array {
                    $start = hrtime(true);
                    $row = $baseline->sql($read.' AND school_id = ?', [$date, $school])->fetchColumn();

                    return [$row, elapsed($start)];
                };
                if ($iteration % 2 === 0) {
                    [$offRow, $off] = $offRead();
                }
                $start = hrtime(true);
                $row = $runtime->sql($read, [$date])->fetchColumn();
                $on = elapsed($start);
                [$offRow, $off] = isset($off) ? [$offRow, $off] : $offRead();
                requireCondition(is_string($row) && $row === $offRow, 'Calendar queries returned different days');
                $explain = 'EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$read;
                $json = $runtime->sql($explain, [$date])->fetchColumn();
                $plan = json_decode($json, true, flags: JSON_THROW_ON_ERROR)[0]['Plan'];
                $params = $indexes = [];
                foreach (explainNodes($plan) as $node) {
                    if (($node['Parent Relationship'] ?? '') === 'InitPlan' && $node['Actual Loops'] === 1
                        && preg_match('/returns (\$\d+)/', $node['Subplan Name'] ?? '', $match)) {
                        $params[] = $match[1];
                    }
                    if (preg_match('/school_id = (\$\d+)/', $node['Index Cond'] ?? '', $match)) {
                        $indexes[] = $match[1];
                    }
                }

                return [$on, $off, $plan['Actual Rows'] === 1 && array_intersect($params, $indexes) !== []];
            });
        });
        $connections = $admin->connections();

        return ['latency_ms' => $on, 'metrics' => $connections + [
            'db_queries' => $admin->queries + $runtime->queries + $baseline->queries + count($connection->getQueryLog()),
            'rls_off_ms' => $off, 'explain_initplan' => $initPlan, 'dataset_rows' => count($schools) * $days,
        ]];
    } finally {
        $manager?->purge();
        $admin->transaction(static function () use ($admin, $schools): void {
            $bind = implode(',', array_fill(0, count($schools), '?'));
            foreach (['org_calendar_days' => 'school_id', 'org_academic_years' => 'school_id', 'org_schools' => 'id'] as $table => $column) {
                $admin->sql("DELETE FROM school.{$table} WHERE {$column} IN ({$bind})", $schools);
            }
        });
    }
}
