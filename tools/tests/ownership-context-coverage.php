<?php

declare(strict_types=1);

require __DIR__.'/../bin/lib/workspace.php';

use function EdufyTools\contextStrings;
use function EdufyTools\readJson;
use function EdufyTools\resolveModuleOwnedTables;
use function EdufyTools\root;

$expect = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$message);
    }
};

$expectError = static function (string $case, callable $run, string $expected) use ($expect): void {
    try {
        $run();
    } catch (RuntimeException $error) {
        $expect(str_contains($error->getMessage(), $expected), "{$case} raised an unexpected error: ".$error->getMessage());
        echo "PASS: {$case} ".$error->getMessage().PHP_EOL;

        return;
    }
    throw new RuntimeException("FAIL {$case} did not raise a RuntimeException");
};

$root = root();
$ownershipPath = $root.'/architecture/manifests/data-ownership.json';
$records = readJson($root.'/architecture/manifests/modules.json')['modules'];
$ownership = readJson($ownershipPath);
$resolved = resolveModuleOwnedTables($records, $ownership);
$expect(count($resolved) === 21 && array_keys($resolved) === contextStrings(array_column($records, 'name')), 'exactly the 21 manifest modules are resolved');
$expect(count($resolved['Journal']) > 2 && in_array('jrn_marks', $resolved['Journal'], true)
    && in_array('lsn_assignments', $resolved['Journal'], true), 'Journal includes jrn_marks and lsn_assignments');

$tableOwners = [];
foreach ($resolved as $module => $tables) {
    $expect($tables === contextStrings($tables), "{$module} tables are sorted and unique");
    foreach ($tables as $table) {
        $expect(! isset($tableOwners[$table]), "{$table} appears in multiple modules");
        $tableOwners[$table] = $module;
    }
}

$covered = 0;
$excluded = 0;
foreach ($ownership['objects'] as $object) {
    if ($object['kind'] !== 'table') {
        continue;
    }
    $table = $object['name'];
    if (($object['technical_carrier'] ?? false) === true) {
        $expect(! isset($tableOwners[$table]), "technical carrier {$table} is excluded from module owns_tables");
        $excluded++;

        continue;
    }
    if (in_array($object['owner_service'], ['runtime', 'integration'], true)) {
        $expect(! isset($tableOwners[$table]), "{$object['owner_service']} table {$table} is excluded from module owns_tables");

        continue;
    }
    $expect(($tableOwners[$table] ?? null) === $object['owner_module'], "{$table} belongs to its declared module");
    $covered++;
}
printf("PASS: %d modules, %d ownership table records, %d Journal tables including jrn_marks and lsn_assignments\n",
    count($resolved), $covered, count($resolved['Journal']));
printf("PASS: %d technical carrier table records are excluded from module owns_tables\n", $excluded);

$raw = file_get_contents($ownershipPath);
$expect(is_string($raw) && ! str_contains($raw, 'Modules/'), 'zero legacy Modules/ occurrences');
$hashed = 0;
$historical = 0;
$checkPaths = static function (array $node, array $originalHashes = []) use (&$checkPaths, $root, $expect, &$hashed, &$historical): void {
    if (isset($node['path']) && is_string($node['path'])) {
        $path = $node['path'];
        $exists = is_file($root.'/'.$path);
        if (($node['path_status'] ?? null) === 'historical_missing') {
            $expect(! $exists, "historical path {$path} is absent on disk");
            $expect(array_key_exists($path, $originalHashes), "original sha256 is known for {$path}");
            $expect(array_key_exists('sha256', $node) && $node['sha256'] === $originalHashes[$path],
                "historical sha256 matches the original for {$path}");
            $historical++;
        } else {
            $expect($exists || ! str_starts_with($path, 'modules/'), "module path {$path} exists on disk");
            if ($exists && array_key_exists('sha256', $node)) {
                $expect($node['sha256'] === hash_file('sha256', $root.'/'.$path), "sha256 matches {$path}");
                $hashed++;
            }
        }
    }
    foreach ($node as $child) {
        if (is_array($child)) {
            $checkPaths($child, $originalHashes);
        }
    }
};
$checkPaths($ownership);
$expect($historical === 0, 'zero historical_missing paths in data-ownership.json');
printf("PASS: zero legacy Modules/ occurrences, %d hashes match on-disk files, zero historical_missing paths\n", $hashed);

$historicalPath = 'modules/school/Journal/database/migrations/t07_removed_with_hash.php';
$historicalPathWithoutHash = 'modules/school/Journal/database/migrations/t07_removed_without_hash.php';
$originalHashes = [$historicalPath => hash('sha256', 'original migration contents'), $historicalPathWithoutHash => null];
$historicalSource = ['path' => $historicalPath, 'path_status' => 'historical_missing', 'sha256' => $originalHashes[$historicalPath]];
$checkPaths([
    $historicalSource,
    [...$historicalSource, 'path' => $historicalPathWithoutHash, 'sha256' => null],
], $originalHashes);
$expect($historical === 2, 'both historical_missing fixtures checked');
echo "PASS: historical_missing preserves the original sha256 or null\n";
$expectError('historical_missing rejects a substituted sha256', static fn () => $checkPaths(
    [...$historicalSource, 'sha256' => hash('sha256', 'different migration contents')], $originalHashes,
), 'historical sha256 matches the original');

$journal = ['name' => 'Journal', 'service' => 'school', 'owns_prefixes' => ['jrn_']];
$schoolOrg = ['name' => 'SchoolOrg', 'service' => 'school'];
$testTable = ['kind' => 'table', 'name' => 'jrn_marks', 'owner_module' => 'Journal', 'owner_service' => 'school'];
$foreignTable = [...$testTable, 'name' => 'jrn_foreign', 'owner_module' => 'SchoolOrg'];

$merged = resolveModuleOwnedTables([[...$journal, 'owns_tables' => ['publications', 'runtime_jobs', 'journal_only']]], [
    'objects' => [
        ['kind' => 'table', 'name' => 'publications', 'owner_service' => 'integration'],
        ['kind' => 'table', 'name' => 'runtime_jobs', 'owner_service' => 'runtime'],
    ],
]);
$expect($merged === ['Journal' => ['journal_only']], 'explicit owns_tables must exclude publications and runtime_jobs without technical_carrier');
echo "PASS: explicit owns_tables excludes integration publications and runtime_jobs without technical_carrier\n";

$expectError('N1', static fn () => resolveModuleOwnedTables(
    [$journal, [...$schoolOrg, 'owns_tables' => ['jrn_marks']]], ['objects' => [$testTable]],
), 'owns_tables conflict');
$expectError('N2', static fn () => resolveModuleOwnedTables([$journal, $schoolOrg], [
    'objects' => [$foreignTable],
]), 'prefix discrepancy');
$allowed = resolveModuleOwnedTables([[...$journal, 'not_owned' => ['jrn_foreign']], $schoolOrg], ['objects' => [$foreignTable]]);
$expect($allowed === ['Journal' => [], 'SchoolOrg' => ['jrn_foreign']], 'N2 not_owned preserves the explicit SchoolOrg owner');
echo "PASS: N2 not_owned preserves the explicit SchoolOrg owner\n";
$expectError('N3', static fn () => resolveModuleOwnedTables([$journal], [
    'objects' => [[...$testTable, 'owner_module' => null]],
]), 'missing or unknown owner_module');
$expectError('N4', static fn () => resolveModuleOwnedTables([[...$journal, 'not_owned' => ['jrn_marks']]], [
    'objects' => [$testTable],
]), 'appears in Journal.not_owned');
$expectError('N5', static fn () => resolveModuleOwnedTables([$journal], [
    'objects' => [[...$testTable, 'owner_service' => 'identity']],
]), 'owner_service mismatch');
