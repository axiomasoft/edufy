<?php

declare(strict_types=1);

// A2.5: blocking gate over a tools/bin/isolation JSON report. Fails unless the service's module code has
// 0 unknown class references and 0 other PHPStan errors, and composer-dependency-analyser exits 0 for every module.
// A report with no PHPStan run is accepted only for a service without modules (bff, e.g. admin).
// Usage: php tools/tests/isolation-gate.php <report.json>

$file = $argv[1] ?? '';
$report = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
if (! is_array($report)) {
    fwrite(STDERR, "isolation-gate: report {$file} missing or invalid\n");
    exit(2);
}
$failures = [];
$phpstan = $report['phpstan'] ?? null;
if ($phpstan === null) {
    if (($report['modules'] ?? []) !== []) {
        $failures[] = 'phpstan did not run although the service has modules';
    }
} else {
    if (($phpstan['exit'] ?? 1) !== 0) {
        $failures[] = 'phpstan exit '.json_encode($phpstan['exit'] ?? null);
    }
    foreach (['unknown_class_refs', 'other_errors'] as $key) {
        if (($phpstan[$key] ?? 0) !== 0) {
            $failures[] = "{$key}=".$phpstan[$key];
        }
    }
    if (($phpstan['general_errors'] ?? []) !== []) {
        $failures[] = 'general errors: '.json_encode($phpstan['general_errors']);
    }
}
foreach ($report['modules'] ?? [] as $module) {
    $cda = $report['dependency_analyser'][$module] ?? null;
    if (! is_array($cda) || ($cda['exit'] ?? 1) !== 0) {
        $failures[] = "dependency analyser {$module}: ".json_encode($cda);
    }
}
$service = (string) ($report['service'] ?? '?');
if ($failures !== []) {
    fwrite(STDERR, "isolation-gate {$service}: FAIL\n  ".implode("\n  ", $failures)."\n");
    exit(1);
}
fwrite(STDOUT, "isolation-gate {$service}: OK\n");
