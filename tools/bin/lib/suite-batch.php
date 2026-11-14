<?php

declare(strict_types=1);

// Serialization and validation for the existing suite shell. No test execution here.
$root = dirname(__DIR__, 3);
function batchWrite(string $path, array $value): void
{
    $temporary = $path.'.tmp';
    if (file_put_contents($temporary, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") === false
        || ! rename($temporary, $path)) {
        throw new RuntimeException('Cannot persist batch result');
    }
}
try {
    $mode = $argv[1] ?? '';
    if ($mode === 'validate') {
        $tuples = json_decode((string) file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($tuples) || ! array_is_list($tuples) || count($tuples) < 1 || count($tuples) > 16) {
            throw new RuntimeException('batch requires 1..16 module tuples');
        }
        $rows = [];
        $manifests = [];
        foreach ($tuples as $tuple) {
            if (! is_array($tuple) || array_diff(array_keys($tuple), ['service', 'module', 'suite', 'filter']) !== []) {
                throw new RuntimeException('unknown batch tuple field');
            }
            foreach (['service' => '/^[a-z][a-z0-9]*$/D', 'module' => '/^[A-Z][A-Za-z0-9]*$/D',
                'suite' => '/^(unit|application|integration)$/D'] as $field => $pattern) {
                if (! is_string($tuple[$field] ?? null) || preg_match($pattern, $tuple[$field]) !== 1) {
                    throw new RuntimeException('invalid batch '.$field);
                }
            }
            $service = $tuple['service'];
            $module = $tuple['module'];
            if (! isset($manifests[$service])) {
                $manifests[$service] = json_decode((string) file_get_contents($root.'/apps/'.$service.'/service.json'), true, flags: JSON_THROW_ON_ERROR);
            }
            $manifest = $manifests[$service];
            if (! in_array($module, $manifest['modules'] ?? [], true) || ! is_dir($root.'/modules/'.$service.'/'.$module)) {
                throw new RuntimeException('batch module does not belong to service');
            }
            if (array_key_exists('filter', $tuple) && (! is_string($tuple['filter']) || $tuple['filter'] === ''
                || str_contains($tuple['filter'], "\0") || strlen($tuple['filter']) > 8192)) {
                throw new RuntimeException('batch filter must be a nonempty string without NUL, at most 8192 bytes');
            }
            // Prefix distinguishes no filter from an encoded filter; whitespace/newlines stay opaque.
            $rows[] = implode(' ', [$service, $module, $tuple['suite'],
                isset($tuple['filter']) ? 'f'.base64_encode($tuple['filter']) : '-']);
        }
        echo implode("\n", $rows)."\n";
    } elseif ($mode === 'init') {
        $rows = file($argv[3], FILE_IGNORE_NEW_LINES);
        $tuples = [];
        foreach ($rows as $n => $row) {
            [$service, $module, $suite, $filter] = explode(' ', $row);
            $tuples[] = ['service' => $service, 'module' => $module, 'suite' => $suite,
                'filter' => $filter === '-' ? null : base64_decode(substr($filter, 1), true),
                'run_id' => $argv[4].'_'.($n + 1), 'status' => 'pending'];
        }
        batchWrite($argv[2], ['status' => 'running', 'exit' => null, 'tuples' => $tuples]);
    } elseif ($mode === 'record') {
        $batch = json_decode((string) file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
        $n = (int) $argv[3] - 1;
        $tuple = $batch['tuples'][$n];
        $exit = (int) $argv[4];
        $result = json_decode((string) @file_get_contents($argv[5]), true);
        $passed = $exit === 0 && is_array($result) && ($result['exit'] ?? null) === 0
            && ($result['runner_exit'] ?? null) === 0 && ($result['status'] ?? null) === 'passed'
            && ($result['kind'] ?? null) === 'module' && ($result['target'] ?? null) === $tuple['module']
            && ($result['service'] ?? null) === $tuple['service'] && ($result['suite'] ?? null) === $tuple['suite']
            && ($result['run_id'] ?? null) === $tuple['run_id'] && is_int($result['tests'] ?? null) && $result['tests'] > 0
            && ($result['passed'] ?? null) === $result['tests'] && ($result['failed'] ?? null) === 0
            && ($result['errors'] ?? null) === 0 && ($result['skipped'] ?? null) === 0;
        $batch['tuples'][$n] += ['raw_exit' => $exit, 'result' => $argv[5], 'runner_status' => $result['status'] ?? null];
        $batch['tuples'][$n]['status'] = $passed ? 'passed' : 'failed';
        batchWrite($argv[2], $batch);
        exit($passed ? 0 : 1);
    } elseif ($mode === 'finish') {
        $batch = json_decode((string) file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
        $exit = (int) $argv[3];
        $passed = $exit === 0 && array_column($batch['tuples'], 'status') === array_fill(0, count($batch['tuples']), 'passed');
        $batch['exit'] = $passed ? 0 : ($exit ?: 1);
        $batch['status'] = $passed ? 'passed' : (in_array($exit, [129, 130, 143], true) ? 'interrupted' : 'failed');
        batchWrite($argv[2], $batch);
        echo 'suite batch: '.$batch['status'].'; '.$argv[2]."\n";
        exit($batch['exit']);
    } else {
        exit(64);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'suite batch: '.$error->getMessage()."\n");
    exit($mode === 'validate' ? 64 : 1);
}
