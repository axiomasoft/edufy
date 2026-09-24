<?php

declare(strict_types=1);

namespace Tests\Support;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use FilesystemIterator;
use Platform\Application\Registry\ModuleRegistryReader;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class ModuleTestSelection
{
    /** @var array<string, array<string, string>> */
    private const OwnedPaths = [
        'Contingent' => [
            'tests/Arch/CompletedTransferDetectorQueryTest.php' => 'cross-cutting architecture ownership: completed transfer detector',
            'tests/Arch/Inv95CoordinatorIsNotMembershipTest.php' => 'cross-cutting architecture ownership: coordinator boundary',
        ],
        'Identity' => [
            'tests/Arch/ConsentAppendOnlyTest.php' => 'cross-cutting architecture ownership: append-only consent',
            'tests/Arch/IdentityParentConsentOwnershipTest.php' => 'cross-cutting architecture ownership: parent consent',
        ],
        'Marketplace' => [
            'tests/Architecture/MarketplaceBiometricBoundaryTest.php' => 'cross-cutting architecture ownership: marketplace biometric boundary',
        ],
        'Platform' => [
            'tests/Arch/ExecutionDiscoveryContractTest.php' => 'cross-cutting architecture ownership: execution discovery',
            'tests/Arch/ModuleRegistryConsistencyTest.php' => 'cross-cutting architecture ownership: module registry',
        ],
    ];

    /** @var array<string, array<string, string>> */
    private const ExplicitConsumerPaths = [
        'Contingent' => [
            'tests/Feature/Notifications/DurableDeliveryTest.php' => 'explicit event consumer: P3.2 notify.route_event delivery',
            'tests/Feature/Notifications/Routing/EventRoutingRegistryTest.php' => 'explicit contract consumer: transfer event routing registry',
            'tests/Feature/Notifications/Routing/TransferConsumerContractTest.php' => 'explicit contract consumer: production TransferNotifier binding and completed-event route',
        ],
    ];

    /** @param list<string> $registeredPaths */
    public function __construct(
        private string $projectRoot,
        private ModuleRegistryReader $registry,
        private array $registeredPaths,
    ) {
        $resolved = realpath($this->projectRoot);

        if ($resolved === false) {
            throw new RuntimeException("Project root does not exist: {$this->projectRoot}");
        }

        $this->projectRoot = rtrim($resolved, DIRECTORY_SEPARATOR);
    }

    public static function fromProject(string $projectRoot): self
    {
        $registry = ModuleRegistryReader::fromMarkdownFile(
            rtrim($projectRoot, DIRECTORY_SEPARATOR).'/docs/03_Dev/design/19_MODULE_MAP.md',
        );

        return new self(
            projectRoot: $projectRoot,
            registry: $registry,
            registeredPaths: self::registeredPathsFromConfig(
                rtrim($projectRoot, DIRECTORY_SEPARATOR).'/phpunit.xml',
            ),
        );
    }

    /**
     * @return array{
     *     module: string,
     *     include_consumers: bool,
     *     paths: list<array{path: string, reasons: list<string>}>,
     *     consumers: list<array{name: string, reason: string}>,
     *     limitations: list<string>
     * }
     */
    public function select(string $moduleName, bool $includeConsumers): array
    {
        if (! $this->registry->hasModule($moduleName)) {
            throw new RuntimeException("Unknown MODULE={$moduleName}; choose one of: ".implode(', ', $this->registry->moduleNames()));
        }

        /** @var array<string, list<string>> $candidates */
        $candidates = [];
        $consumers = [];
        $this->addModuleCandidates($candidates, $moduleName, "module owner: {$moduleName}");
        $this->addDeclaredPaths($candidates, self::OwnedPaths[$moduleName] ?? []);

        if ($includeConsumers) {
            foreach ($this->registry->modules() as $module) {
                if (! in_array($moduleName, $module['depends_on'], true)) {
                    continue;
                }

                $consumer = $module['name'];
                $reason = "registry reverse depends_on: {$consumer} -> {$moduleName}";
                $consumers[] = ['name' => $consumer, 'reason' => $reason];
                $this->addModuleCandidates($candidates, $consumer, $reason);
                $this->addDeclaredPaths($candidates, self::OwnedPaths[$consumer] ?? []);
            }

            foreach (self::ExplicitConsumerPaths[$moduleName] ?? [] as $path => $reason) {
                $candidates[$path][] = $reason;
            }
        }

        $paths = $this->expandAndValidate($candidates);

        if ($paths === []) {
            throw new RuntimeException("MODULE={$moduleName} selected no registered *Test.php files.");
        }

        return [
            'module' => $moduleName,
            'include_consumers' => $includeConsumers,
            'paths' => $paths,
            'consumers' => $consumers,
            'limitations' => $includeConsumers
                ? ['Selection covers registry reverse depends_on plus explicit event/contract consumers; unknown dynamic relationships require `make test`.']
                : ['Direct selection does not claim consumer completeness; use INCLUDE_CONSUMERS=1 or `make test` for wider impact.'],
        ];
    }

    /** @param list<array{path: string, reasons: list<string>}> $paths */
    public function writeManifest(array $paths, string $manifestPath, string $containerRoot = '/var/www/html'): void
    {
        $document = new DOMDocument;
        $document->preserveWhiteSpace = true;
        $document->formatOutput = true;

        if (! $document->load($this->projectRoot.'/phpunit.xml')) {
            throw new RuntimeException('Cannot load phpunit.xml.');
        }

        $root = $document->documentElement;
        if (! $root instanceof DOMElement) {
            throw new RuntimeException('phpunit.xml has no document element.');
        }

        $root->setAttribute('bootstrap', rtrim($containerRoot, '/').'/tests/bootstrap.php');
        $root->setAttribute('executionOrder', 'default');
        $xpath = new DOMXPath($document);
        $testsuites = $xpath->query('/phpunit/testsuites');

        if (! $testsuites instanceof DOMNodeList || $testsuites->length !== 1) {
            throw new RuntimeException('phpunit.xml must contain one testsuites element.');
        }

        $testsuitesNode = $testsuites->item(0);
        if (! $testsuitesNode instanceof DOMElement) {
            throw new RuntimeException('phpunit.xml testsuites element is invalid.');
        }

        while ($testsuitesNode->firstChild !== null) {
            $testsuitesNode->removeChild($testsuitesNode->firstChild);
        }

        $suite = $document->createElement('testsuite');
        $suite->setAttribute('name', 'SelectedModule');
        $testsuitesNode->appendChild($suite);

        foreach ($paths as $entry) {
            $file = $document->createElement('file', rtrim($containerRoot, '/').'/'.$entry['path']);
            $suite->appendChild($file);
        }

        $sourceDirectories = $xpath->query('/phpunit/source//directory');
        if ($sourceDirectories instanceof DOMNodeList) {
            foreach ($sourceDirectories as $directory) {
                if ($directory instanceof DOMElement && ! str_starts_with(trim($directory->textContent), '/')) {
                    $directory->textContent = rtrim($containerRoot, '/').'/'.trim($directory->textContent);
                }
            }
        }

        $directory = dirname($manifestPath);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create module runner directory: {$directory}");
        }

        if ($document->save($manifestPath) === false) {
            throw new RuntimeException("Cannot write PHPUnit manifest: {$manifestPath}");
        }
    }

    /** @return list<string> */
    public static function discoveryIds(string $xmlPath): array
    {
        return self::xmlIds($xmlPath, '//*[local-name()="testMethod"]', static function (DOMElement $node): string {
            return $node->getAttribute('id');
        });
    }

    /** @return list<string> */
    public static function junitIds(string $xmlPath): array
    {
        return self::xmlIds($xmlPath, '//*[local-name()="testcase"]', static function (DOMElement $node): string {
            return $node->getAttribute('class').'::'.$node->getAttribute('name');
        });
    }

    /** @return list<string> */
    public static function eventIds(string $eventLogPath): array
    {
        $contents = file_get_contents($eventLogPath);
        if ($contents === false) {
            throw new RuntimeException("Cannot read PHPUnit event log: {$eventLogPath}");
        }

        preg_match_all('/^Test Preparation Started \((.+)\)$/m', $contents, $matches);

        return $matches[1] ?? [];
    }

    /** @param list<string> $ids
     * @return list<string>
     */
    public static function assertUniqueIds(array $ids, string $source): array
    {
        $counts = array_count_values($ids);
        $duplicates = array_keys(array_filter($counts, static fn (int $count): bool => $count > 1));

        if ($duplicates !== []) {
            throw new RuntimeException("Duplicate test IDs in {$source}: ".implode(', ', $duplicates));
        }

        return $ids;
    }

    /** @param list<string> $discovered
     * @param  list<string>  $executed
     */
    public static function assertSameIds(array $discovered, array $executed): void
    {
        $discovered = array_map(self::normalizeId(...), $discovered);
        $executed = array_map(self::normalizeId(...), $executed);
        self::assertUniqueIds($discovered, 'normalized discovery');
        self::assertUniqueIds($executed, 'normalized junit');
        sort($discovered);
        sort($executed);

        if ($discovered === $executed) {
            return;
        }

        $missing = array_values(array_diff($discovered, $executed));
        $unexpected = array_values(array_diff($executed, $discovered));

        throw new RuntimeException(
            'Discovery/run test ID mismatch; missing: '.implode(', ', $missing).'; unexpected: '.implode(', ', $unexpected),
        );
    }

    /** @param list<string> $discovered
     * @param  list<string>  $executed
     */
    public static function assertSameInternalIds(array $discovered, array $executed): void
    {
        sort($discovered);
        sort($executed);

        if ($discovered === $executed) {
            return;
        }

        $missing = array_values(array_diff($discovered, $executed));
        $unexpected = array_values(array_diff($executed, $discovered));

        throw new RuntimeException(
            'Discovery/runtime test ID mismatch; missing: '.implode(', ', $missing).'; unexpected: '.implode(', ', $unexpected),
        );
    }

    public static function normalizeId(string $id): string
    {
        [$class, $name] = array_pad(explode('::', $id, 2), 2, '');
        $class = str_starts_with($class, 'P\\') ? substr($class, 2) : $class;

        $dataset = '';
        if (preg_match('/^(.*) with data set (.+)$/', $name, $match) === 1) {
            [, $name, $dataset] = $match;
        } elseif (preg_match('/^(.*)#(.+)$/', $name, $match) === 1) {
            [, $name, $dataset] = $match;
        }

        foreach (['__pest_evaluable_', 'test_'] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                $name = substr($name, strlen($prefix));
                break;
            }
        }

        $name = preg_replace('/[^\pL\pN]+/u', '', strtolower($name)) ?? $name;
        $dataset = preg_replace('/[^\pL\pN]+/u', '', strtolower($dataset)) ?? $dataset;

        return strtolower($class).'::'.$name.($dataset === '' ? '' : '#'.$dataset);
    }

    /** @param array<string, list<string>> $candidates */
    private function addModuleCandidates(array &$candidates, string $moduleName, string $reason): void
    {
        foreach ([
            "tests/Feature/{$moduleName}",
            "tests/Unit/{$moduleName}",
            "tests/Integration/{$moduleName}",
            "Modules/{$moduleName}/tests",
        ] as $path) {
            $candidates[$path][] = $reason;
        }
    }

    /** @param array<string, list<string>> $candidates
     * @param  array<string, string>  $declaredPaths
     */
    private function addDeclaredPaths(array &$candidates, array $declaredPaths): void
    {
        foreach ($declaredPaths as $path => $reason) {
            $candidates[$path][] = $reason;
        }
    }

    /** @param array<string, list<string>> $candidates
     * @return list<array{path: string, reasons: list<string>}>
     */
    private function expandAndValidate(array $candidates): array
    {
        /** @var array<string, array{path: string, reasons: list<string>}> $selected */
        $selected = [];

        foreach ($candidates as $candidate => $reasons) {
            $absolute = $this->absolutePath($candidate);

            if (! file_exists($absolute)) {
                continue;
            }

            $files = is_file($absolute)
                ? [$absolute]
                : $this->testFiles($absolute);

            if (is_dir($absolute) && $this->directoryHasFiles($absolute) && ! $this->isRegistered($absolute)) {
                throw new RuntimeException("Non-empty test candidate is outside phpunit.xml suites: {$candidate}");
            }

            foreach ($files as $file) {
                if (! $this->isRegistered($file)) {
                    throw new RuntimeException('Test file is outside phpunit.xml suites: '.$this->relativePath($file));
                }

                $real = realpath($file);
                if ($real === false) {
                    throw new RuntimeException("Cannot resolve test file: {$file}");
                }

                $relative = $this->relativePath($real);
                if (! isset($selected[$real])) {
                    $selected[$real] = ['path' => $relative, 'reasons' => []];
                }

                $selected[$real]['reasons'] = array_values(array_unique([
                    ...$selected[$real]['reasons'],
                    ...$reasons,
                ]));
            }
        }

        uasort($selected, function (array $left, array $right): int {
            $leftResetsDatabase = $this->resetsDatabase($left['path']);
            $rightResetsDatabase = $this->resetsDatabase($right['path']);

            return ($leftResetsDatabase <=> $rightResetsDatabase)
                ?: ($left['path'] <=> $right['path']);
        });

        return array_values($selected);
    }

    private function absolutePath(string $relative): string
    {
        $path = $this->projectRoot.'/'.ltrim($relative, '/');
        $real = realpath($path);

        if ($real === false) {
            return $path;
        }

        if (! str_starts_with($real, $this->projectRoot.'/')) {
            throw new RuntimeException("Test candidate escapes project root: {$relative}");
        }

        return $real;
    }

    /** @return list<string> */
    private function testFiles(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private function directoryHasFiles(string $directory): bool
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                return true;
            }
        }

        return false;
    }

    private function resetsDatabase(string $relativePath): bool
    {
        $contents = file_get_contents($this->projectRoot.'/'.$relativePath);

        return $contents !== false && str_contains($contents, 'DatabaseMigrations');
    }

    private function isRegistered(string $path): bool
    {
        $real = realpath($path);
        if ($real === false) {
            return false;
        }

        foreach ($this->registeredPaths as $registered) {
            $registeredReal = realpath($this->projectRoot.'/'.ltrim($registered, '/'));
            if ($registeredReal === false) {
                continue;
            }

            if (is_file($registeredReal) && $real === $registeredReal) {
                return true;
            }

            if (is_dir($registeredReal) && ($real === $registeredReal || str_starts_with($real, $registeredReal.'/'))) {
                return true;
            }
        }

        return false;
    }

    private function relativePath(string $path): string
    {
        if (! str_starts_with($path, $this->projectRoot.'/')) {
            throw new RuntimeException("Path is outside project root: {$path}");
        }

        return substr($path, strlen($this->projectRoot) + 1);
    }

    /** @return list<string> */
    private static function registeredPathsFromConfig(string $configPath): array
    {
        $document = new DOMDocument;
        if (! $document->load($configPath)) {
            throw new RuntimeException("Cannot load PHPUnit config: {$configPath}");
        }

        $xpath = new DOMXPath($document);
        $nodes = $xpath->query('/phpunit/testsuites/testsuite/*[self::directory or self::file]');

        if (! $nodes instanceof DOMNodeList) {
            throw new RuntimeException('PHPUnit testsuite paths were not found.');
        }

        $paths = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $paths[] = trim($node->textContent);
            }
        }

        return array_values(array_unique($paths));
    }

    /** @return list<string> */
    private static function xmlIds(string $xmlPath, string $query, callable $map): array
    {
        $document = new DOMDocument;
        if (! $document->load($xmlPath)) {
            throw new RuntimeException("Cannot load test result XML: {$xmlPath}");
        }

        $nodes = (new DOMXPath($document))->query($query);
        if (! $nodes instanceof DOMNodeList) {
            throw new RuntimeException("Cannot query test result XML: {$xmlPath}");
        }

        $ids = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $ids[] = $map($node);
            }
        }

        return $ids;
    }
}
