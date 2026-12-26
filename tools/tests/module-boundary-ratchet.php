<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

$root = dirname(__DIR__, 2);
require $root.'/tools/vendor/autoload.php';

function runDeptrac(string $cwd, string $config, array $options = []): array
{
    global $root;
    $args = [PHP_BINARY, $root.'/tools/vendor/bin/deptrac', 'analyse', '--config-file='.$config,
        '--no-progress', '--no-cache', '--no-ansi', ...$options];
    exec('cd '.escapeshellarg($cwd).' && '.implode(' ', array_map('escapeshellarg', $args)).' 2>&1', $lines, $exit);

    return [$exit, implode("\n", $lines)];
}

$tmp = sys_get_temp_dir().'/edufy-module-boundary-'.bin2hex(random_bytes(8));
if (! mkdir($tmp, 0700)) {
    throw new RuntimeException("Cannot create {$tmp}");
}
try {
    $dir = $root.'/tools/deptrac';
    $declared = [];
    foreach ((Yaml::parseFile($dir.'/modules-baseline.yaml')['deptrac']['skip_violations'] ?? []) as $source => $targets) {
        foreach ($targets as $target) {
            if (str_starts_with($source, 'SchoolOrg\\') && str_starts_with($target, 'Contingent\\')) {
                throw new RuntimeException("Forbidden baseline pair: {$source} -> {$target}");
            }
            $declared[] = "{$source} -> {$target}";
        }
    }
    $matched = [];
    foreach (['school', 'commerce', 'content', 'community'] as $service) {
        [$exit, $output] = runDeptrac($tmp, $dir."/modules-{$service}.yaml", ['--formatter=json', '--report-skipped']);
        if ($exit !== 0) {
            throw new RuntimeException("Deptrac {$service} exited {$exit}:\n{$output}");
        }
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        if ($report['Report']['Violations'] !== 0 || $report['Report']['Errors'] !== 0) {
            throw new RuntimeException("Unexpected Deptrac findings for {$service}:\n{$output}");
        }
        $pairs = [];
        foreach ($report['files'] as $file) {
            foreach ($file['messages'] as $message) {
                if ($message['type'] !== 'warning'
                    || preg_match('/^(\S+) should not depend on (\S+) \(/', $message['message'], $edge) !== 1) {
                    throw new RuntimeException('Unexpected Deptrac diagnostic: '.$message['message']);
                }
                $pairs[$edge[1].' -> '.$edge[2]] = true;
            }
        }
        $matched += $pairs;
        printf("%s: 0 violations, %d baseline pairs\n", $service, count($pairs));
    }
    sort($declared);
    $used = array_keys($matched);
    sort($used);
    $unmatched = array_diff($declared, $used);
    if ($unmatched !== []) {
        throw new RuntimeException("UnmatchedSkippedViolations in modules-baseline.yaml:\n".implode("\n", $unmatched));
    }
    if ($declared !== $used) {
        throw new RuntimeException('Declared baseline pairs do not match the skipped violations.');
    }
    if (($argv[1] ?? null) === '--baseline-only') {
        echo "module-boundary baseline: PASS\n";

        return;
    }

    // Use the real school collectors and rules with a new source class.
    $config = Yaml::parseFile($dir.'/modules-school.yaml');
    $config['imports'] = [$dir.'/modules-baseline.yaml'];
    $config['deptrac']['paths'] = [$tmp];
    file_put_contents($tmp.'/deptrac.yaml', Yaml::dump($config, 8));
    file_put_contents($tmp.'/RatchetProbe.php', <<<'FIXTURE'
<?php

namespace Clubs\Application;

use SchoolOrg\Domain\Models\School;

final class RatchetProbe
{
    public function __construct(public School $school) {}
}
FIXTURE);
    [$exit, $output] = runDeptrac($tmp, $tmp.'/deptrac.yaml', ['--formatter=console']);
    $expected = 'Clubs\\Application\\RatchetProbe must not depend on SchoolOrg\\Domain\\Models\\School (Clubs_Internal on SchoolOrg_Internal)';
    if ($exit !== 1 || ! str_contains($output, $expected) || ! str_contains($output, 'Errors: 0')) {
        throw new RuntimeException("Expected a new class-pair violation, got exit {$exit}:\n{$output}");
    }
    echo $output."\nmodule-boundary-ratchet: PASS\n";
} finally {
    foreach (new FilesystemIterator($tmp, FilesystemIterator::SKIP_DOTS) as $file) {
        unlink($file->getPathname());
    }
    rmdir($tmp);
}
