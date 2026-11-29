<?php

declare(strict_types=1);

// Review F4: the single required check of the Tests workflow. GitHub counts a `skipped` job as success and the
// matrix jobs have dynamic names, so branch protection cannot require them; this gate (job `ci-gate`, `if: always()`)
// fails unless every blocking job really succeeded.
//   NEEDS=<toJSON(needs)>  IMPACT_ANY=<needs.impact.outputs.any>  php tools/tests/ci-gate.php
// Rules: a job must be present and `success`. The only legitimate skip is a service-scoped matrix job (isolation,
// service-suites) when the impact selection found nothing to test (IMPACT_ANY=false and impact itself succeeded).
// failure, cancelled, skipped anywhere else, or a job missing from `needs` = FAIL (exit 1); unreadable input = exit 2.

// dependency-review is paused with the workflow job until GitHub Code Security is available.
// The required contracts job includes the blocking OpenAPI 3.1 oasdiff N/N-1 check.
const REQUIRED = ['impact', 'workspace', 'isolation', 'db-clean-install', 'test-contours', 'contracts', 'service-suites', 'quality', 'ci-negatives', 'composer-audit', 'secret-scan', 'target-architecture'];
const SKIPPABLE = ['isolation', 'service-suites'];

$needs = json_decode((string) getenv('NEEDS'), true);
if (! is_array($needs) || $needs === []) {
    fwrite(STDERR, "ci-gate: NEEDS is missing or not a JSON object\n");
    exit(2);
}
$any = getenv('IMPACT_ANY');
$failures = [];
foreach (REQUIRED as $job) {
    $result = $needs[$job]['result'] ?? null;
    if ($result === 'success') {
        continue;
    }
    if ($result === 'skipped' && in_array($job, SKIPPABLE, true) && $any === 'false' && ($needs['impact']['result'] ?? null) === 'success') {
        continue;
    }
    $failures[] = $job.': '.($result ?? 'missing from needs');
}
foreach (array_diff(array_keys($needs), REQUIRED) as $extra) {
    $failures[] = $extra.': in needs but unknown to tools/tests/ci-gate.php REQUIRED';
}
if ($failures !== []) {
    fwrite(STDERR, "ci-gate: FAIL\n  ".implode("\n  ", $failures)."\n");
    exit(1);
}
fwrite(STDOUT, 'ci-gate: OK ('.count(REQUIRED)." blocking jobs)\n");
