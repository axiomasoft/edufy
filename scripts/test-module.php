<?php

declare(strict_types=1);

use Edufy\Testing\ModuleTestProcess;
use Tests\Support\ModuleTestSelection;
use Tests\Support\TestResourceGuard;

require dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/tests/Support/TestResourceGuard.php';
require_once dirname(__DIR__).'/tests/Support/ModuleTestSelection.php';
require_once dirname(__DIR__).'/packages/testing/src/ModuleTestProcess.php';

$root = dirname(__DIR__);
$module = trim((string) getenv('MODULE'));
$includeConsumersValue = getenv('INCLUDE_CONSUMERS');
$includeConsumersValue = $includeConsumersValue === false ? '0' : $includeConsumersValue;

try {
    if ($module === '') {
        throw new RuntimeException('MODULE обязателен: make test-module MODULE=<name>.');
    }

    if (! in_array($includeConsumersValue, ['', '0', '1'], true)) {
        throw new RuntimeException('INCLUDE_CONSUMERS допускает только 0 или 1.');
    }

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--parallel' || str_starts_with($argument, '--parallel=')) {
            throw new RuntimeException('--parallel закрыт до проверки отдельного process-token resource contract.');
        }
    }

    foreach (['TEST_QUEUE_MODE', 'TEST_CACHE_MODE'] as $optionalMode) {
        if (getenv($optionalMode) === '') {
            putenv($optionalMode);
            unset($_ENV[$optionalMode], $_SERVER[$optionalMode]);
        }
    }

    TestResourceGuard::configure();
    $selector = ModuleTestSelection::fromProject($root);
    $selection = $selector->select($module, $includeConsumersValue === '1');
    $artifactRoot = TestResourceGuard::storageRoot().'/module-runner/'.strtolower($module).'-'.($includeConsumersValue === '1' ? 'consumers' : 'direct');
    $relativeArtifactRoot = substr($artifactRoot, strlen($root) + 1);
    $containerArtifactRoot = '/var/www/html/'.$relativeArtifactRoot;

    if (! is_dir($artifactRoot) && ! mkdir($artifactRoot, 0775, true) && ! is_dir($artifactRoot)) {
        throw new RuntimeException("Cannot create module runner artifact directory: {$artifactRoot}");
    }

    $manifest = $artifactRoot.'/phpunit.xml';
    $discoveryXml = $artifactRoot.'/discovery.xml';
    $junitXml = $artifactRoot.'/junit.xml';
    $eventLog = $artifactRoot.'/events.log';
    file_put_contents(
        $artifactRoot.'/selection.json',
        json_encode($selection, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL,
    );

    echo "MODULE_TEST_SELECTION module={$module} include_consumers=".($selection['include_consumers'] ? '1' : '0').PHP_EOL;
    foreach ($selection['paths'] as $path) {
        echo 'PATH '.$path['path'].' | '.implode(' | ', $path['reasons']).PHP_EOL;
    }
    foreach ($selection['limitations'] as $limitation) {
        echo "LIMITATION {$limitation}".PHP_EOL;
    }

    if ($selection['status'] === 'no-tests') {
        $result = [
            'module' => $module,
            'include_consumers' => $selection['include_consumers'],
            'paths' => 0,
            'test_ids' => 0,
            'timings_seconds' => [],
            'artifacts' => $relativeArtifactRoot,
            'exit_code' => 2,
            'status' => 'NO TESTS',
            'reason' => $selection['empty_reason'],
            'owner' => $module,
            'p5_gap' => $selection['p5_gap'],
        ];
        file_put_contents(
            $artifactRoot.'/result.json',
            json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL,
        );

        fwrite(
            STDERR,
            "MODULE_TEST_NO_TESTS module={$module} owner={$module} reason=\"{$selection['empty_reason']}\" p5_gap=\"{$selection['p5_gap']}\"".PHP_EOL,
        );
        exit(2);
    }

    $selector->writeManifest($selection['paths'], $manifest);

    $commands = [
        'preflight' => ['bash', 'scripts/test-resource-run.sh', 'preflight'],
        'discovery' => [
            'bash',
            'scripts/test-resource-run.sh',
            'test',
            "--module-manifest={$containerArtifactRoot}/phpunit.xml",
            "--list-tests-xml={$containerArtifactRoot}/discovery.xml",
            '--no-output',
        ],
        'run' => [
            'bash',
            'scripts/test-resource-run.sh',
            'test',
            "--module-manifest={$containerArtifactRoot}/phpunit.xml",
            "--log-junit={$containerArtifactRoot}/junit.xml",
            "--log-events-text={$containerArtifactRoot}/events.log",
        ],
    ];
    $timings = [];

    foreach ($commands as $name => $command) {
        $started = hrtime(true);
        $exitCode = ModuleTestProcess::run(
            command: $command,
            workingDirectory: $root,
            stdoutPath: "{$artifactRoot}/{$name}.stdout.log",
            stderrPath: "{$artifactRoot}/{$name}.stderr.log",
        );
        $timings[$name] = round((hrtime(true) - $started) / 1_000_000_000, 3);

        echo file_get_contents("{$artifactRoot}/{$name}.stdout.log") ?: '';
        fwrite(STDERR, file_get_contents("{$artifactRoot}/{$name}.stderr.log") ?: '');
        echo "MODULE_TEST_CHILD phase={$name} exit={$exitCode} seconds={$timings[$name]}".PHP_EOL;

        if ($exitCode !== 0) {
            exit($exitCode);
        }

        if ($name === 'discovery') {
            $discovered = ModuleTestSelection::assertUniqueIds(
                ModuleTestSelection::discoveryIds($discoveryXml),
                'discovery',
            );

            if ($discovered === []) {
                throw new RuntimeException("MODULE={$module} discovery returned zero test IDs.");
            }

            echo 'MODULE_TEST_IDS discovered='.count($discovered).PHP_EOL;
        }
    }

    $executed = ModuleTestSelection::assertUniqueIds(ModuleTestSelection::eventIds($eventLog), 'runtime events');
    ModuleTestSelection::assertSameInternalIds($discovered, $executed);
    $junitIds = ModuleTestSelection::assertUniqueIds(ModuleTestSelection::junitIds($junitXml), 'junit');
    ModuleTestSelection::assertSameIds($discovered, $junitIds);

    if (count($junitIds) !== count($executed)) {
        throw new RuntimeException('JUnit testcase count does not match runtime event IDs.');
    }
    $result = [
        'module' => $module,
        'include_consumers' => $selection['include_consumers'],
        'paths' => count($selection['paths']),
        'test_ids' => count($executed),
        'timings_seconds' => $timings,
        'artifacts' => $relativeArtifactRoot,
        'exit_code' => 0,
    ];
    file_put_contents(
        $artifactRoot.'/result.json',
        json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL,
    );

    echo 'MODULE_TEST_RESULT '.json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'MODULE_TEST_ERROR '.$exception->getMessage().PHP_EOL);
    exit(2);
}
