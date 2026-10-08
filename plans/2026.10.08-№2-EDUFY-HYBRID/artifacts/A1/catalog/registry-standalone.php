<?php

declare(strict_types=1);

// Reproducible pure PHP check: no Composer autoload, Laravel bootstrap, or DB.
$catalogRoot = dirname(__DIR__, 5);
$catalogChecks = 0;
$catalogBasePaths = [];

function base_path(string $path = ''): string
{
    global $catalogRoot, $catalogBasePaths;

    $catalogBasePaths[] = $path;

    return $catalogRoot.'/'.$path;
}

function catalogCheck(bool $condition, string $message): void
{
    global $catalogChecks;

    if (! $condition) {
        throw new RuntimeException($message);
    }

    $catalogChecks++;
}

require $catalogRoot.'/Modules/Platform/src/Contracts/ModuleCatalog.php';
require $catalogRoot.'/Modules/Platform/src/Application/Registry/ModuleRegistryReader.php';
require $catalogRoot.'/tests/Support/ModuleTestSelection.php';

$reader = Platform\Application\Registry\ModuleRegistryReader::fromProjectMap();
catalogCheck($catalogBasePaths === ['architecture/manifests/modules.json'], 'Runtime requested a noncanonical source.');
catalogCheck(count($reader->modules()) === 21, 'Wrong module count.');
catalogCheck($reader->ownerOfTable('org_clubs') === 'Clubs', 'Exact ownership exception changed.');
catalogCheck($reader->ownerOfTable('org_schools') === 'SchoolOrg', 'School ownership changed.');
catalogCheck($reader->ownerOfTable('jrn_parent_digest') === 'Analytics', 'Cross-prefix exact ownership changed.');
catalogCheck($reader->ownerOfTable('att_files') === 'Files', 'Prefix ownership changed.');
catalogCheck($reader->ownerOfTable('unowned_sample') === null, 'Unknown table gained an owner.');
catalogCheck($reader->tableAccessViolation('Clubs', 'org_clubs') === null, 'Owned table denied.');
catalogCheck(str_contains($reader->tableAccessViolation('SchoolOrg', 'org_clubs') ?? '', 'Clubs'), 'Foreign table is no longer denied.');
catalogCheck($reader->ownerOfTable('att_unregistered_table') === null, 'Unknown prefixed table gained an owner.');
catalogCheck($reader->tableAccessViolation('Files', 'att_unregistered_table') !== null, 'Unknown prefixed table was authorized.');
catalogCheck($reader->ownerOfTable('crs_courses') === null, 'Absent skeleton table was treated as implemented.');
catalogCheck($reader->ownerOfTable('chatom_channels') === 'Messenger', 'Package table lost its exact owner.');

$view = Platform\Application\Registry\ModuleRegistryReader::fromMarkdownFile($catalogRoot.'/docs/03_Dev/design/19_MODULE_MAP.md');
catalogCheck($reader->modules() === $view->modules(), 'Generated view differs from canonical data.');
$snapshot = json_decode(file_get_contents(__DIR__.'/legacy-registry-snapshot.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($snapshot['registry']['modules'] as $index => $legacy) {
    catalogCheck(array_intersect_key($reader->modules()[$index], $legacy) === $legacy, 'Historical module fields changed.');
}

foreach ([
    '{"schema_version":2,"catalog_version":1,"modules":[]}',
    '{"schema_version":1,"catalog_version":2,"modules":[]}',
    '{"schema_version":1,"catalog_version":1,"modules":[]}',
    '{"schema_version":true,"catalog_version":1,"modules":[]}',
    '{"modules":[]}',
    'null',
    '[]',
    '"modules"',
    '{broken',
] as $invalid) {
    $rejected = false;
    try {
        Platform\Application\Registry\ModuleRegistryReader::fromJson($invalid);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    catalogCheck($rejected, 'Malformed/versioned canonical document was accepted.');
}

$empty = Platform\Application\Registry\ModuleRegistryReader::fromMarkdown("```json\n{\"modules\":[]}\n```");
catalogCheck($empty->modules() === [], 'Legacy fixture compatibility changed.');
$canonicalJson = file_get_contents($catalogRoot.'/architecture/manifests/modules.json');
$table = ['kind' => 'table', 'name' => 'owned_table', 'owner_module' => 'Files'];
foreach ([
    null,
    ['schema_version' => 2, 'objects' => [$table]],
    ['schema_version' => 1, 'objects' => []],
    ['schema_version' => 1, 'objects' => [$table, $table]],
    ['schema_version' => 1, 'objects' => [array_replace($table, ['owner_module' => 'Unknown'])]],
] as $invalidOwnership) {
    $rejected = false;
    try {
        Platform\Application\Registry\ModuleRegistryReader::fromJson(
            $canonicalJson,
            $invalidOwnership === null ? null : json_encode($invalidOwnership, JSON_THROW_ON_ERROR),
        );
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    catalogCheck($rejected, 'Invalid or missing exact table ownership was accepted.');
}
$selector = Tests\Support\ModuleTestSelection::fromProject($catalogRoot);
foreach (['Journal', 'Government'] as $module) {
    $selection = $selector->select($module, false);
    catalogCheck($selection['paths'] !== [], 'Test selection became empty for '.$module);
}

echo json_encode([
    'result' => 'PASS',
    'checks' => $catalogChecks,
    'source' => 'architecture/manifests/modules.json',
    'legacy_module_records_preserved' => 21,
    'selection_modules' => ['Journal', 'Government'],
    'application_booted' => false,
    'database_accessed' => false,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
