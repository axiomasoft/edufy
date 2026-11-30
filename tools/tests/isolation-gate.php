<?php

declare(strict_types=1);

// Blocking gate over a tools/bin/isolation JSON report. The module list comes from the service
// manifest (apps/<service>/service.json), never from the report: the report is only evidence to check against it.
// Fails unless the report is named after its service, covers exactly the manifest modules, analysed at least one
// PHP file, has 0 unknown class references and 0 other PHPStan errors, and composer-dependency-analyser exits 0 for
// every module. A service without modules or app presentation providers (e.g. admin) needs no PHPStan run.
// Limit (review r2 R-2): "analysed at least one PHP file" is checked via scanned_php_files, which counts the *.php
// files under the paths handed to PHPStan, not the files PHPStan actually parsed (its JSON output lists only files
// with findings). An excludePaths/ignore that drops every input file is therefore not detected by this gate.
// Usage: php tools/tests/isolation-gate.php <report.json>   (exit 1 FAIL, 2 unreadable input)

require_once dirname(__DIR__).'/bin/lib/ast-facts.php';

const CDA_COUNTERS = ['exit', 'shadow dependencies', 'unused dependencies', 'unknown classes'];

// Standalone acceptance run. With a report argument the gate only reads CI artifacts.
if ($argc === 1) {
    require_once dirname(__DIR__).'/bin/isolation';
    $root = dirname(__DIR__, 2);
    $out = $root.'/storage/hybrid/modernization/T30/isolation-gate';
    foreach (['ai', 'student', 'admin'] as $id) {
        passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/tools/bin/isolation').' '.$id.' --out='.escapeshellarg($out), $code);
        if ($code !== 0) {
            exit($code);
        }
        passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($out.'/'.$id.'.json'), $code);
        if ($code !== 0) {
            exit($code);
        }
        $config = $out.'/'.$id.'/phpstan.neon';
        if ($id !== 'admin' && ! str_contains(file_get_contents($config), "\n    noImplicitQueryBuilderCall: true\n")) {
            throw new RuntimeException("Generated configuration {$config} does not enable noImplicitQueryBuilderCall");
        }
    }
    $report = json_decode(file_get_contents($out.'/ai.json'), true, flags: JSON_THROW_ON_ERROR);
    $report['ast_facts']['path'] = $out.'/'.$report['ast_facts']['path'];
    $tmp = $out.'/invalid-report-'.bin2hex(random_bytes(8));
    if (! mkdir($tmp, 0700)) {
        throw new RuntimeException("Cannot create {$tmp}");
    }
    $file = $tmp.'/ai.json';
    try {
        $cases = ['missing counters' => []];
        foreach (CDA_COUNTERS as $key) {
            $cases[$key] = [$key => 1];
        }
        $cases['error'] = ['error' => 'invalid JUnit'];
        $cases['unused-ignore'] = ['unused-ignore' => 1];
        foreach ($cases as $label => $counts) {
            $invalid = $report;
            $invalid['dependency_analyser']['AiCore'] = $counts === [] ? ['exit' => 0]
                : $counts + $report['dependency_analyser']['AiCore'];
            file_put_contents($file, json_encode($invalid, JSON_THROW_ON_ERROR));
            $lines = [];
            exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($file).' 2>&1', $lines, $code);
            if ($code !== 1 || ! str_contains(implode("\n", $lines), 'dependency analyser AiCore:')) {
                throw new RuntimeException("Gate accepted {$label}: ".implode("\n", $lines));
            }
            echo "isolation-gate rejects {$label}\n";
        }
        // Even an explicit grant cannot admit tenant-postgres. Unknown Axioma packages fail closed.
        $pins = EdufyTools\pinnedSubpackages();
        $pins['axiomasoft/tenant-postgres'] = ['consumers' => ['ai']];
        mkdir($tmp.'/vendor/composer', 0700, true);
        file_put_contents($tmp.'/composer.lock', json_encode([
            'packages' => [['name' => 'agentools/sdk'], ['name' => 'axiomasoft/packman-panels']],
            'packages-dev' => [['name' => 'axiomasoft/unpinned']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($tmp.'/vendor/composer/installed.json', json_encode([
            'packages' => [['name' => 'axiomasoft/tenant-postgres']],
        ], JSON_THROW_ON_ERROR));
        $violations = EdufyTools\packageAllowlistViolations($tmp, 'ai', $pins);
        if ($violations !== [
            ['source' => 'composer.lock', 'package' => 'axiomasoft/packman-panels'],
            ['source' => 'composer.lock', 'package' => 'axiomasoft/unpinned'],
            ['source' => 'vendor/composer/installed.json', 'package' => 'axiomasoft/tenant-postgres'],
        ]) {
            throw new RuntimeException('Unexpected package allowlist result: '.json_encode($violations));
        }
        foreach (['package_allowlist_violations' => $violations,
            'external_namespace_violations' => [['file' => 'src/Domain/Fixture.php', 'class' => 'Chatom\\Fixture']]] as $key => $entries) {
            foreach ([null, $entries] as $invalidValue) {
                $invalid = $report;
                unset($invalid[$key]);
                if ($invalidValue !== null) {
                    $invalid[$key] = $invalidValue;
                }
                file_put_contents($file, json_encode($invalid, JSON_THROW_ON_ERROR));
                $lines = [];
                exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($file).' 2>&1', $lines, $code);
                if ($code !== 1 || ! str_contains(implode("\n", $lines), $key.'=')) {
                    throw new RuntimeException("Gate accepted missing or nonempty {$key}");
                }
            }
        }
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $fixture) {
            if (is_file($tmp.'/'.$fixture)) {
                unlink($tmp.'/'.$fixture);
            }
        }
        foreach ([$tmp.'/vendor/composer', $tmp.'/vendor', $tmp] as $directory) {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }
    exit(0);
}

$file = $argv[1];
$report = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
if (! is_array($report)) {
    fwrite(STDERR, "isolation-gate: report {$file} missing or invalid\n");
    exit(2);
}
$service = (string) ($report['service'] ?? '');
$name = basename($file, '.json');
$manifestFile = dirname(__DIR__, 2).'/apps/'.$name.'/service.json';
$manifest = preg_match('/^[a-z][a-z0-9-]*$/', $name) === 1 && is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : null;
if (! is_array($manifest) || ! is_array($manifest['modules'] ?? null)) {
    fwrite(STDERR, "isolation-gate: no apps/{$name}/service.json for report file {$name}.json\n");
    exit(2);
}
$failures = [];
foreach (['package_allowlist_violations', 'external_namespace_violations'] as $key) {
    if (($report[$key] ?? null) !== []) {
        $failures[] = "{$key}=".json_encode($report[$key] ?? null, JSON_UNESCAPED_SLASHES);
    }
}
if ($service !== $name) {
    $failures[] = "report.service '{$service}' does not match the report file name '{$name}'";
}
$expected = array_values($manifest['modules']);
$reported = array_values($report['modules'] ?? []);
sort($expected);
sort($reported);
if ($expected !== $reported) {
    $failures[] = 'report modules '.json_encode($reported).' differ from service.json '.json_encode($expected);
}
$phpstan = $report['phpstan'] ?? null;
$empty = $expected === [] && ($manifest['app_providers'] ?? []) === [];
if ($empty && $manifest['kind'] === 'bff') {
    $root = dirname(__DIR__, 2);
    foreach (EdufyTools\buildVendorMirrorMap($root, $manifest) as $path) {
        if (EdufyTools\astFactsPhpFiles($root.'/'.$path)->valid()) {
            $empty = false;
            break;
        }
    }
}
if ($empty) {
    if ($phpstan !== null) {
        $failures[] = 'phpstan result present for a service without modules';
    }
} elseif (! is_array($phpstan)) {
    $failures[] = 'phpstan did not run although the service has production modules/presentation';
} else {
    if (($phpstan['no_implicit_query_builder_call'] ?? null) !== true) {
        $failures[] = 'PHPStan configuration does not enable noImplicitQueryBuilderCall';
    }
    if (($phpstan['exit'] ?? 1) !== 0) {
        $failures[] = 'phpstan exit '.json_encode($phpstan['exit'] ?? null);
    }
    if (! is_int($phpstan['scanned_php_files'] ?? null) || $phpstan['scanned_php_files'] < 1) {
        $failures[] = 'phpstan analysed no PHP files (scanned_php_files='.json_encode($phpstan['scanned_php_files'] ?? null).')';
    }
    foreach (['unknown_class_refs', 'other_errors'] as $key) {
        if (($phpstan[$key] ?? null) !== 0) {
            $failures[] = "{$key}=".json_encode($phpstan[$key] ?? null);
        }
    }
    if (($phpstan['general_errors'] ?? null) !== []) {
        $failures[] = 'general errors: '.json_encode($phpstan['general_errors'] ?? null);
    }
}
foreach ($expected as $module) {
    $cda = $report['dependency_analyser'][$module] ?? null;
    if (! is_array($cda) || array_key_exists('error', $cda)
        || array_diff_key(array_fill_keys(CDA_COUNTERS, 0), $cda) !== []
        || array_filter(array_diff_key($cda, ['unknown_classes_by_owner' => true]), static fn ($count): bool => $count !== 0) !== []) {
        $failures[] = "dependency analyser {$module}: ".json_encode($cda);
    }
}
$factsPath = $report['ast_facts']['path'] ?? '';
if (is_string($factsPath) && $factsPath !== '' && ! str_starts_with($factsPath, '/')) {
    $factsPath = dirname($file).'/'.$factsPath;
}
$facts = is_string($factsPath) && is_file($factsPath) ? json_decode(file_get_contents($factsPath), true) : null;
if (($report['ast_facts']['status'] ?? null) !== 'complete' || ($facts['schema_version'] ?? null) !== 'edufy.ast-facts.v1'
    || ($facts['service'] ?? null) !== $name || ($facts['modules'] ?? null) !== $manifest['modules']
    || ($facts['kind'] ?? null) !== ($empty ? 'bff_empty' : $manifest['kind'])
    || ($facts['coverage']['status'] ?? null) !== 'complete' || ($facts['coverage']['phpstan_exit'] ?? null) !== 0
    || ($facts['coverage']['general_errors'] ?? null) !== [] || ($facts['coverage']['scanned_php_files'] ?? null) !== ($phpstan['scanned_php_files'] ?? 0)) {
    $failures[] = 'missing or inconsistent AST facts for '.$name;
}
foreach (EdufyTools\AST_FACT_SECTIONS as $section) {
    if (! is_array($facts[$section] ?? null) || ! array_is_list($facts[$section]) || ($empty && $facts[$section] !== [])) {
        $failures[] = "invalid AST facts section {$section}";
    }
}
if ($failures !== []) {
    fwrite(STDERR, "isolation-gate {$name}: FAIL\n  ".implode("\n  ", $failures)."\n");
    exit(1);
}
fwrite(STDOUT, "isolation-gate {$name}: OK\n");
