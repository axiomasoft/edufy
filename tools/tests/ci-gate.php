<?php

declare(strict_types=1);

// Single required check of .github/workflows/tests.yml.
//   NEEDS=<toJSON(needs)> IMPACT_ANY=<needs.changes.outputs.any> [REQUIRED=<json array>] php tools/tests/ci-gate.php
//
// When REQUIRED is provided (from tools/ci/plan.py), every job in REQUIRED (excluding ci-gate itself)
// must be `success`; jobs outside REQUIRED may be `skipped` only.
// Without REQUIRED (legacy probe mode), enforces ALL_JOBS with SKIPPABLE = isolation, service-suites when IMPACT_ANY=false.

const ALL_JOBS = [
    'changes',
    'preflight',
    'dependencies',
    'workspace',
    'lint',
    'phpstan',
    'arch-quality',
    'fast-gate',
    'contracts',
    'schema-squawk',
    'db-clean-install',
    'test-contours',
    'isolation',
    'service-suites',
    'ci-negatives',
    'docker-security',
];
const SKIPPABLE = ['isolation', 'service-suites', 'schema-squawk', 'docker-security', 'db-clean-install'];

$needs = json_decode((string) getenv('NEEDS'), true);
if (! is_array($needs) || $needs === []) {
    fwrite(STDERR, "ci-gate: NEEDS is missing or not a JSON object\n");
    exit(2);
}

$rawRequired = getenv('REQUIRED');
$planned = null;
if (is_string($rawRequired) && $rawRequired !== '') {
    $decoded = json_decode($rawRequired, true);
    if (! is_array($decoded) || ! array_is_list($decoded)) {
        fwrite(STDERR, "ci-gate: REQUIRED is invalid JSON array\n");
        exit(2);
    }
    $planned = array_values(array_unique(array_filter($decoded, is_string(...))));
}

$any = getenv('IMPACT_ANY');
$failures = [];
$expected = $planned ?? ALL_JOBS;

foreach ($expected as $job) {
    if ($job === 'ci-gate') {
        continue;
    }
    $result = $needs[$job]['result'] ?? null;
    if ($result === 'success') {
        continue;
    }
    if ($planned === null && $result === 'skipped' && in_array($job, SKIPPABLE, true) && $any === 'false' && ($needs['changes']['result'] ?? null) === 'success') {
        continue;
    }
    $failures[] = $job.': '.($result ?? 'missing from needs');
}

foreach (array_diff(array_keys($needs), ALL_JOBS) as $extra) {
    $failures[] = $extra.': in needs but unknown to tools/tests/ci-gate.php ALL_JOBS';
}

if ($planned !== null) {
    foreach ($needs as $job => $info) {
        $result = $info['result'] ?? null;
        if ($result !== 'success' && $result !== 'skipped') {
            $msg = $job.': '.($result ?? 'missing');
            if (! in_array($msg, $failures, true)) {
                $failures[] = $msg;
            }
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, "ci-gate: FAIL\n  ".implode("\n  ", $failures)."\n");
    exit(1);
}

fwrite(STDOUT, 'ci-gate: OK ('.count($expected)." blocking jobs)\n");
