<?php

declare(strict_types=1);

// Standalone CLI regressions: disposable fixtures, no vendor, database or repository-wide checks.
$passed = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
};
$temporary = sys_get_temp_dir().'/edufy-target-architecture-'.bin2hex(random_bytes(8));
$put = static function (string $path, string $contents) use ($temporary): void {
    $absolute = $temporary.'/'.$path;
    if (! is_dir(dirname($absolute))) {
        mkdir(dirname($absolute), 0777, true);
    }
    if (file_put_contents($absolute, $contents) === false) {
        throw new RuntimeException('Cannot write fixture: '.$path);
    }
};
$json = static function (string $path, mixed $value) use ($put): void {
    $put($path, json_encode($value, JSON_THROW_ON_ERROR));
};
$invoke = static function (array $arguments = ['--json']) use ($temporary): array {
    $command = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $temporary.'/tools/tests/target-architecture.php', ...$arguments]));
    exec($command.' 2>&1', $output, $exit);

    return [$exit, implode(PHP_EOL, $output)];
};
$specification = static function (array $assertions) use ($json): void {
    $json('tools/tests/target-architecture.json', [
        'version' => 1,
        'sections' => ['regression' => ['item' => 'P1.4', 'assert' => $assertions]],
    ]);
};
$run = static function (string $name, array $assertions, int $want, ?string $diagnostic = null) use ($specification, $invoke, $expect): array {
    $specification($assertions);
    [$exit, $output] = $invoke();
    $expect($exit === $want, $name.' exits '.$want.'; got '.$exit.': '.$output);
    if ($want === 64) {
        $expect(str_starts_with($output, 'target-architecture: '), $name.' reports a specification error');
    } else {
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $section = $result['sections']['regression'];
        $expect($section['pass'] === ($want === 0), $name.' has the expected JSON verdict');
        $expect(($section['violations'] === []) === ($want === 0), $name.' has the expected violations');
        $output = implode(PHP_EOL, $section['violations']);
    }
    if ($diagnostic !== null) {
        $expect(str_contains($output, $diagnostic), $name.' includes diagnostic '.$diagnostic.': '.$output);
    }
    echo 'PASS '.$name.PHP_EOL;

    return $section ?? [];
};
$grep = static fn (string $kind, array $paths, array $exclude = []): array => [
    'kind' => $kind, 'pattern' => 'needle', 'paths' => $paths, 'exclude' => $exclude,
];

try {
    $source = file_get_contents(__DIR__.'/target-architecture.php');
    if ($source === false) {
        throw new RuntimeException('Cannot read evaluator source.');
    }
    $put('tools/tests/target-architecture.php', $source);
    $put('search/clean.txt', 'clean');
    $put('search/match.txt', 'needle');
    $put('search/blank.txt', '');
    mkdir($temporary.'/empty');

    // F1: every configured path must contribute searchable files, even if another path matches.
    foreach (['grep_absent' => 'search/clean.txt', 'grep_present' => 'search/match.txt'] as $kind => $valid) {
        foreach (['missing.txt', 'missing-directory', 'missing-*.txt', 'empty', 'empty/*.txt'] as $path) {
            $assertion = $grep($kind, [$path]);
            $run($kind.' rejects '.$path, [$assertion], 1, 'No searchable files for '.$path);
            $assertion['paths'] = [$valid, $path];
            $run($kind.' rejects partially empty search '.$path, [$assertion], 1, 'No searchable files for '.$path);
        }
        $run($kind.' accepts a searchable file', [$grep($kind, [$valid])], 0);
        $run($kind.' accepts a matching glob', [$grep($kind, [substr($valid, 0, -4).'.*'])], 0);
        $run($kind.' rejects an explicitly excluded path', [$grep($kind, [$valid], [$valid])], 1, 'No searchable files for '.$valid);
        $run($kind.' rejects a partially excluded search', [$grep($kind, [$valid, 'search/blank.txt'], ['search/blank.txt'])], 1, 'No searchable files for search/blank.txt');
    }
    $run('grep_absent searches an empty file', [$grep('grep_absent', ['search/blank.txt'])], 0);
    $run('grep_present rejects an empty file without a match', [$grep('grep_present', ['search/blank.txt'])], 1, 'No match for needle');
    $run('grep_present preserves aggregate matching across existing paths', [$grep('grep_present', ['search/clean.txt', 'search/match.txt'])], 0);
    $run('grep_present rejects existing files without a match', [$grep('grep_present', ['search/clean.txt'])], 1, 'No match for needle');
    $run('grep_absent reports a forbidden match', [$grep('grep_absent', ['search/match.txt'])], 1, 'Forbidden match in search/match.txt');
    $result = $run('grep_absent retains matches alongside missing paths', [$grep('grep_absent', ['missing.txt', 'search/match.txt'])], 1, 'No searchable files for missing.txt');
    $expect(in_array('grep_absent: Forbidden match in search/match.txt', $result['violations'], true), 'partial search also reports forbidden content');
    $result = $run('overlapping search paths report a forbidden file once', [$grep('grep_absent', ['search', 'search/match.txt'])], 1, 'Forbidden match in search/match.txt');
    $expect(count($result['violations']) === 1, 'overlapping paths deduplicate matches');

    // Exclusions still prune content, and must never turn the entire search into a PASS.
    foreach (['vendor', 'storage', 'node_modules', '.git', '.private', '.context'] as $ignored) {
        $put('ignored/'.$ignored.'/match.txt', 'needle');
        $put($ignored.'/match.txt', 'needle');
        foreach (['grep_absent', 'grep_present'] as $kind) {
            $run($kind.' rejects direct ignored path '.$ignored, [$grep($kind, [$ignored])], 1, 'No searchable files for '.$ignored);
            $run($kind.' rejects nested ignored path '.$ignored, [$grep($kind, ['ignored/'.$ignored])], 1, 'No searchable files for ignored/'.$ignored);
        }
    }
    foreach (['grep_absent', 'grep_present'] as $kind) {
        $run($kind.' rejects a tree containing only ignored files', [$grep($kind, ['ignored'])], 1, 'No searchable files for ignored');
    }
    $put('ignored/clean.txt', 'clean');
    $run('default exclusions prune forbidden content', [$grep('grep_absent', ['ignored'])], 0);
    $run('ignored content cannot satisfy grep_present', [$grep('grep_present', ['ignored'])], 1, 'No match for needle');
    $put('custom/clean.txt', 'clean');
    $put('custom/match.lock', 'needle');
    $put('custom/skipped/nested/match.txt', 'needle');
    $exclude = ['*.lock', 'custom/skipped'];
    $run('custom file and directory exclusions preserve a nonempty search', [$grep('grep_absent', ['custom'], $exclude)], 0);
    $run('custom exclusions cannot satisfy grep_present', [$grep('grep_present', ['custom'], $exclude)], 1, 'No match for needle');
    foreach (['grep_absent', 'grep_present'] as $kind) {
        $run($kind.' rejects a fully excluded glob', [$grep($kind, ['custom/*.lock'], $exclude)], 1, 'No searchable files for custom/*.lock');
        $run($kind.' rejects a tree emptied by custom exclusions', [$grep($kind, ['custom'], ['*.lock', 'custom/skipped', 'custom/clean.txt'])], 1, 'No searchable files for custom');
    }

    // F3: nonempty assertions cannot be bypassed with [] or an empty string entry.
    $listFields = [
        'path_exists' => 'paths', 'path_absent' => 'paths',
        'ops_present' => 'ops', 'ops_absent' => 'ops',
        'handler_bound' => 'ops', 'producer_test' => 'ops',
        'grep_present' => 'paths', 'grep_absent' => 'paths',
        'passport_headings' => 'headings',
    ];
    foreach ($listFields as $kind => $field) {
        $assertion = ['kind' => $kind, 'pattern' => 'needle', 'files' => 'search/*.txt'];
        $assertion[$field] = [];
        $run($kind.' rejects an empty '.$field.' list', [$assertion], 64, 'regression.'.$kind.'.'.$field);
        $assertion[$field] = [''];
        $run($kind.' rejects an empty string in '.$field, [$assertion], 64, 'regression.'.$kind.'.'.$field);
    }
    foreach (['apps_exact', 'modules_exact'] as $kind) {
        $run($kind.' intentionally accepts an empty expected directory list', [['kind' => $kind, 'value' => []]], 0);
        $run($kind.' rejects an empty directory name', [['kind' => $kind, 'value' => ['']]], 64, 'regression.'.$kind.'.value');
    }
    $run('empty exclusion lists are optional filters', [$grep('grep_absent', ['search/clean.txt'])], 0);
    $run('empty exclusion strings are invalid', [$grep('grep_absent', ['search/clean.txt'], [''])], 64, 'regression.grep_absent.exclude');
    $run('events_present rejects an empty event list', [['kind' => 'events_present', 'events' => []]], 64, 'Invalid events');
    $run('service_field rejects empty expectations', [['kind' => 'service_field', 'field' => 'display_name', 'expect' => []]], 64, 'Invalid field/expect');
    $run('empty sections are invalid', [], 64, 'Invalid section');
    $run('unknown assertion kinds are invalid', [['kind' => 'unknown']], 64, 'Unknown assertion kind');
    $run('invalid PCRE patterns are invalid specifications', [['kind' => 'grep_absent', 'pattern' => '[', 'paths' => ['search']]], 64, 'Invalid PCRE pattern');

    // N1: absence must be proved against a discovered, nonempty operation universe.
    foreach (['ops_absent', 'ops_present'] as $kind) {
        $assertion = ['kind' => $kind, 'ops' => ['school.visibility.check']];
        $run($kind.' rejects missing catalogs', [$assertion], 1, 'No operation catalogs discovered');
        $json('contracts/school/http/v1/operations.json', ['operations' => []]);
        $run($kind.' rejects an empty operation universe', [$assertion], 1, 'No operations discovered');
        $put('contracts/school/http/v1/operations.json', '');
        $run($kind.' rejects an empty catalog file', [$assertion], 1, 'Invalid JSON');
        unlink($temporary.'/contracts/school/http/v1/operations.json');
    }
    $json('contracts/school/http/v1/operations.json', ['operations' => [['id' => 'school.visibility.check']]]);
    $run('ops_absent proves absence in a nonempty catalog', [['kind' => 'ops_absent', 'ops' => ['platform.settings.snapshot']]], 0);
    $run('ops_absent rejects a discovered forbidden operation', [['kind' => 'ops_absent', 'ops' => ['school.visibility.check']]], 1, 'Unexpected operation');

    // The canonical cells search excludes only its own specification, and still finds live references.
    $canonical = json_decode(file_get_contents(__DIR__.'/target-architecture.json'), true, 512, JSON_THROW_ON_ERROR);
    $cellSearch = array_values(array_filter($canonical['sections']['cells']['assert'], static fn (array $a): bool => $a['kind'] === 'grep_absent'))[0];
    $cellSearch['fixture_reference'] = 'apps/'.'learn'.'ing';
    foreach ($cellSearch['paths'] as $path) {
        $put($path === 'compose.yaml' ? $path : $path.'/clean.txt', 'clean');
    }
    $run('canonical cells search accepts a clean nonempty tree and its own specification', [$cellSearch], 0);
    $withoutSelfExclusion = $cellSearch;
    $withoutSelfExclusion['exclude'] = array_values(array_diff($cellSearch['exclude'], ['tools/tests/target-architecture.json']));
    $run('canonical self exclusion prevents an actual specification self match', [$withoutSelfExclusion], 1, 'Forbidden match in tools/tests/target-architecture.json');
    foreach (['apps/', 'contracts/', '', '', ''] as $index => $prefix) {
        foreach (['aca'.'demy', 'learn'.'ing'] as $owner) {
            $forbidden = match ($index) {
                0, 1 => $prefix.$owner,
                2 => $owner.'_runtime',
                3 => "'".$owner."'",
                4 => '"'.$owner.'"',
            };
            foreach (['packages', 'tools/bin', 'tools/tests', '.github', 'docker', 'modules', 'apps', 'contracts'] as $path) {
                $put($path.'/live-reference.txt', $forbidden);
                $run('canonical cells search rejects live '.$index.' reference in '.$path.' ('.$owner.')', [$cellSearch], 1, 'Forbidden match in '.$path.'/live-reference.txt');
                unlink($temporary.'/'.$path.'/live-reference.txt');
            }
        }
    }
    $run('canonical cells search is clean after live probes are removed', [$cellSearch], 0);

    // Existing assertion semantics remain usable, including school-wide bindings and kebab paths.
    $json('apps/school/service.json', ['display_name' => 'school-core']);
    $json('contracts/school/http/v1/operations.json', ['operations' => [['id' => 'school.visibility.check']]]);
    $put('contracts/school/events/clubs.attendance.recorded/v1.schema.json', '{}');
    $put('modules/school/SchoolOrg/src/Handlers.php', "<?php\n\$handlers->bind(\n    'school.visibility.check', \$handler);\n");
    $put('modules/school/Journal/tests/VisibilityTest.php', "<?php\n// school.visibility.check\n// /internal/v1/schedule-source/term-starts-on\n");
    $put('modules/school/SchoolOrg/CONTEXT.md', "# SchoolOrg\n## Purpose\n## Owner\n");
    $put('modules/school/Journal/CONTEXT.md', "# Journal\n## Purpose\n## Owner\n");
    $positive = [
        ['kind' => 'apps_exact', 'value' => ['school']],
        ['kind' => 'modules_exact', 'value' => ['modules/school/SchoolOrg', 'modules/school/Journal']],
        ['kind' => 'path_exists', 'paths' => ['search/blank.txt', 'empty']],
        ['kind' => 'path_absent', 'paths' => ['missing.txt']],
        ['kind' => 'ops_present', 'ops' => ['school.visibility.check']],
        ['kind' => 'ops_absent', 'ops' => ['platform.settings.snapshot']],
        ['kind' => 'events_present', 'events' => [['producer' => 'school', 'name' => 'clubs.attendance.recorded', 'version' => 1]]],
        ['kind' => 'handler_bound', 'ops' => ['school.visibility.check']],
        ['kind' => 'producer_test', 'ops' => ['school.visibility.check', 'school.schedule_source.term_starts_on']],
        $grep('grep_present', ['search/clean.txt', 'search/match.txt']),
        $grep('grep_absent', ['search/clean.txt']),
        ['kind' => 'service_field', 'field' => 'display_name', 'expect' => ['school' => 'school-core']],
        ['kind' => 'passport_headings', 'headings' => ['Purpose', 'Owner'], 'files' => 'modules/*/*/CONTEXT.md'],
    ];
    $run('all assertion kinds retain existing positive semantics', $positive, 0);
    [$exit, $output] = $invoke([]);
    $expect($exit === 0 && $output === 'PASS regression (P1.4)', 'text output retains PASS section and item');
    [$exit, $output] = $invoke(['--section=regression', '--list']);
    $expect($exit === 0 && $output === 'regression', 'section selection and list output remain available');
    [$exit, $output] = $invoke(['--section=unknown']);
    $expect($exit === 64 && str_contains($output, 'Unknown section: unknown'), 'unknown section exits 64');
    unlink($temporary.'/tools/tests/target-architecture.json');
    [$exit, $output] = $invoke();
    $expect($exit === 64 && str_contains($output, 'Cannot read file:'), 'missing specification exits 64');
} finally {
    if (is_dir($temporary)) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($temporary);
    }
}

echo 'target architecture evaluator: '.$passed." pass\n";
