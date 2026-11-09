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
        'AiCore' => [
            'tests/Arch/AgentRegistryCoverageTest.php' => 'cross-cutting architecture ownership: agent registry',
            'tests/Arch/AiCoreBiometricBoundaryTest.php' => 'cross-cutting architecture ownership: biometric boundary',
            'tests/Arch/AiCoreForeignModelsTest.php' => 'cross-cutting architecture ownership: foreign models',
            'tests/Arch/AiCoreLlmBoundaryTest.php' => 'cross-cutting architecture ownership: LLM boundary',
            'tests/Arch/AiCoreNoGenerativeVideoTest.php' => 'cross-cutting architecture ownership: video boundary',
            'tests/Arch/AiCoreVoiceBoundaryTest.php' => 'cross-cutting architecture ownership: voice boundary',
            'tests/Feature/Crisis' => 'cross-cutting process ownership: crisis contour',
        ],
        'Billing' => [
            'tests/Arch/BillingAiContentContractsSurfaceTest.php' => 'cross-cutting architecture ownership: AI content billing surface',
            'tests/Arch/BillingAiCoreBoundaryTest.php' => 'cross-cutting architecture ownership: AI billing boundary',
            'tests/Arch/BillingPerimeterTest.php' => 'cross-cutting architecture ownership: billing perimeter',
            'tests/Arch/LedgerWritePathTest.php' => 'cross-cutting architecture ownership: ledger write path',
        ],
        'Clubs' => [
            'tests/Arch/ClubJournalContractsTest.php' => 'cross-cutting architecture ownership: Journal contract',
            'tests/Arch/ClubMembershipContractsTest.php' => 'cross-cutting architecture ownership: membership contract',
            'tests/Arch/ClubVettingContractsTest.php' => 'cross-cutting architecture ownership: vetting contract',
        ],
        'Contingent' => [
            'tests/Arch/CompletedTransferDetectorQueryTest.php' => 'cross-cutting architecture ownership: completed transfer detector',
            'tests/Arch/Inv95CoordinatorIsNotMembershipTest.php' => 'cross-cutting architecture ownership: coordinator boundary',
        ],
        'ContentStudio' => [
            'tests/Arch/ContentStudioProviderBoundaryTest.php' => 'cross-cutting architecture ownership: provider boundary',
            'tests/Feature/Invariants/ContentEngine' => 'cross-cutting invariant ownership: content engine',
            'tests/Feature/Invariants/ContentEngineIsolationTest.php' => 'cross-cutting invariant ownership: content engine isolation',
            'tests/Feature/Invariants/KnowledgeBase' => 'cross-cutting invariant ownership: knowledge base',
            'tests/Feature/Invariants/KnowledgeBasePerimeterTest.php' => 'cross-cutting invariant ownership: knowledge base perimeter',
        ],
        'Identity' => [
            'tests/Arch/ConsentAppendOnlyTest.php' => 'cross-cutting architecture ownership: append-only consent',
            'tests/Arch/IdentityParentConsentOwnershipTest.php' => 'cross-cutting architecture ownership: parent consent',
        ],
        'Marketplace' => [
            'tests/Architecture/MarketplaceBiometricBoundaryTest.php' => 'cross-cutting architecture ownership: marketplace biometric boundary',
        ],
        'Platform' => [
            'tests/Arch/DataLifecycleCoverageTest.php' => 'cross-cutting architecture ownership: data lifecycle registry',
            'tests/Arch/ExecutionDiscoveryContractTest.php' => 'cross-cutting architecture ownership: execution discovery',
            'tests/Arch/Inv07TenancyAllowlistTest.php' => 'cross-cutting architecture ownership: tenancy allowlist',
            'tests/Arch/ModuleRegistryConsistencyTest.php' => 'cross-cutting architecture ownership: module registry',
            'tests/Arch/TenantBypassTest.php' => 'cross-cutting architecture ownership: tenant bypass',
            'tests/Arch/TenantScopeCoverageTest.php' => 'cross-cutting architecture ownership: tenant scope coverage',
            'tests/Arch/TenantSqlGuardMetadataSeamTest.php' => 'cross-cutting architecture ownership: SQL guard metadata seam',
            'tests/Unit/Arch' => 'cross-cutting unit ownership: architecture tooling',
            'tests/Unit/Testing' => 'cross-cutting unit ownership: test tooling',
        ],
    ];

    /** @var array<string, string> */
    private const GlobalPaths = [
        'tests/Arch/AppIsBootstrapOnlyTest.php' => 'global architecture gate: application bootstrap boundary',
        'tests/Arch/FoundationContractsSurfaceTest.php' => 'global architecture gate: foundation contract surface',
        'tests/Arch/IsolationPerimeterTest.php' => 'global architecture gate: isolation perimeter',
        'tests/Arch/NoImplicitSchoolResolutionTest.php' => 'global architecture gate: school resolution',
        'tests/Arch/RemainingContractsSurfaceTest.php' => 'global architecture gate: remaining contract surface',
        'tests/Arch/SingleWritePathTest.php' => 'global architecture gate: single write path',
        'tests/Feature/HealthCheckTest.php' => 'global application gate: health endpoint',
        'tests/Feature/Infrastructure' => 'global infrastructure gate',
        'tests/Feature/Installation' => 'global installation gate',
        'tests/Feature/Invariants/Communications' => 'global integration gate: communications invariants',
        'tests/Feature/Invariants/CommunicationsPerimeterTest.php' => 'global integration gate: communications perimeter',
        'tests/Feature/Lifecycle/CommunicationsLifecycleTest.php' => 'global integration gate: communications lifecycle',
        'tests/Feature/Schema/CommunicationsSchemaTest.php' => 'global integration gate: communications schema',
    ];

    /** @var array<string, array<string, string>> */
    private const ExplicitConsumerPaths = [
        'Contingent' => [
            'modules/notifications/Notifications/tests/Feature/DurableDeliveryTest.php' => 'explicit event consumer: P3.2 notify.route_event delivery',
            'modules/notifications/Notifications/tests/Feature/Routing/EventRoutingRegistryTest.php' => 'explicit contract consumer: transfer event routing registry',
            'modules/notifications/Notifications/tests/Feature/Routing/TransferConsumerContractTest.php' => 'explicit contract consumer: production TransferNotifier binding and completed-event route',
        ],
    ];

    /** @var array<string, array<string, string>> */
    private const ExplicitConsumers = [
        'Contingent' => [
            'Notifications' => 'documented binding/event consumer: transfer-notifications/v1',
        ],
    ];

    /** @param list<string> $registeredPaths */
    public function __construct(
        private string $projectRoot,
        private ModuleRegistryReader $registry,
        private array $registeredPaths,
        private array $ownedPaths = [],
        private array $globalPaths = [],
        private array $explicitConsumerPaths = [],
        private array $explicitConsumers = [],
    ) {
        $resolved = realpath($this->projectRoot);

        if ($resolved === false) {
            throw new RuntimeException("Project root does not exist: {$this->projectRoot}");
        }

        $this->projectRoot = rtrim($resolved, DIRECTORY_SEPARATOR);
    }

    public static function fromProject(string $projectRoot): self
    {
        $registry = ModuleRegistryReader::fromJsonFile(
            rtrim($projectRoot, DIRECTORY_SEPARATOR).'/architecture/manifests/modules.json',
        );

        return new self(
            projectRoot: $projectRoot,
            registry: $registry,
            registeredPaths: self::registeredPathsFromConfig(
                rtrim($projectRoot, DIRECTORY_SEPARATOR).'/phpunit.xml',
            ),
            ownedPaths: self::OwnedPaths,
            globalPaths: self::GlobalPaths,
            explicitConsumerPaths: self::ExplicitConsumerPaths,
            explicitConsumers: self::ExplicitConsumers,
        );
    }

    /**
     * @return array{
     *     module: string,
     *     include_consumers: bool,
     *     paths: list<array{path: string, reasons: list<string>}>,
     *     consumers: list<array{name: string, reason: string}>,
     *     limitations: list<string>,
     *     status: 'ready'|'no-tests',
     *     empty_reason: null|string,
     *     p5_gap: null|string
     * }
     */
    public function select(string $moduleName, bool $includeConsumers): array
    {
        if (! $this->registry->hasModule($moduleName)) {
            throw new RuntimeException("Unknown MODULE={$moduleName}; choose one of: ".implode(', ', $this->registry->moduleNames()));
        }

        $this->assertOwnershipCurrent();

        /** @var array<string, list<string>> $candidates */
        $candidates = [];
        $consumers = [];
        $this->addModuleCandidates($candidates, $moduleName, "module owner: {$moduleName}");
        $this->addDeclaredPaths($candidates, $this->ownedPaths[$moduleName] ?? []);

        if ($includeConsumers) {
            foreach ($this->registry->modules() as $module) {
                if (! in_array($moduleName, $module['depends_on'], true)) {
                    continue;
                }

                $consumer = $module['name'];
                $reason = "registry reverse depends_on: {$consumer} -> {$moduleName}";
                $consumers[] = ['name' => $consumer, 'reason' => $reason];
                $this->addModuleCandidates($candidates, $consumer, $reason);
                $this->addDeclaredPaths($candidates, $this->ownedPaths[$consumer] ?? []);
            }

            foreach ($this->explicitConsumerPaths[$moduleName] ?? [] as $path => $reason) {
                $candidates[$path][] = $reason;
            }

            foreach ($this->explicitConsumers[$moduleName] ?? [] as $consumer => $reason) {
                if (! in_array($consumer, array_column($consumers, 'name'), true)) {
                    $consumers[] = ['name' => $consumer, 'reason' => $reason];
                }
            }
        }

        $paths = $this->expandAndValidate($candidates);
        $empty = $paths === [];

        return [
            'module' => $moduleName,
            'include_consumers' => $includeConsumers,
            'paths' => $paths,
            'consumers' => $consumers,
            'limitations' => $includeConsumers
                ? ['Selection covers registry reverse depends_on plus explicit event/contract consumers; unknown dynamic relationships require `make test`.']
                : ['Direct selection does not claim consumer completeness; use INCLUDE_CONSUMERS=1 or `make test` for wider impact.'],
            'status' => $empty ? 'no-tests' : 'ready',
            'empty_reason' => $empty ? 'No registered *Test.php files are attributed to the module.' : null,
            'p5_gap' => $empty ? "P5 must add business evidence for {$moduleName}." : null,
        ];
    }

    /** @return list<string> */
    public function ownershipIssues(): array
    {
        $issues = [];
        /** @var array<string, string> $attributed */
        $attributed = [];

        foreach ($this->ownedPaths as $moduleName => $paths) {
            if (! $this->registry->hasModule($moduleName)) {
                $issues[] = "Ownership declares unknown module {$moduleName}.";
            }

            foreach ($paths as $path => $reason) {
                $this->attributeDeclaredPath($attributed, $issues, $path, "owner {$moduleName}: {$reason}");
            }
        }

        foreach ($this->globalPaths as $path => $reason) {
            $this->attributeDeclaredPath($attributed, $issues, $path, "global gate: {$reason}");
        }

        foreach ($this->explicitConsumerPaths as $provider => $paths) {
            if (! $this->registry->hasModule($provider)) {
                $issues[] = "Consumer map declares unknown provider {$provider}.";
            }

            foreach (array_keys($paths) as $path) {
                $absolute = $this->absolutePath($path);

                if (! is_file($absolute) || ! str_ends_with($absolute, 'Test.php')) {
                    $issues[] = "Stale consumer path: {$provider} -> {$path}.";

                    continue;
                }

                if (! $this->isRegistered($absolute)) {
                    $issues[] = "Consumer path is outside phpunit.xml suites: {$provider} -> {$path}.";
                }
            }
        }

        foreach ($this->explicitConsumers as $provider => $consumers) {
            if (! $this->registry->hasModule($provider)) {
                $issues[] = "Consumer relationship declares unknown provider {$provider}.";
            }

            foreach (array_keys($consumers) as $consumer) {
                if (! $this->registry->hasModule($consumer)) {
                    $issues[] = "Consumer relationship declares unknown consumer {$consumer}.";
                }
            }
        }

        foreach ($this->registeredTestFiles() as $path) {
            if ($this->conventionalOwner($path) !== null || isset($attributed[$path])) {
                continue;
            }

            $issues[] = "Cross-cutting test has no owner or global gate: {$path}.";
        }

        foreach (glob($this->projectRoot.'/modules/*/*/tests') ?: [] as $directory) {
            $files = $this->testFiles($directory);
            if ($files === []) {
                continue;
            }

            $moduleName = basename(dirname($directory));
            if (! $this->registry->hasModule($moduleName)) {
                $issues[] = "Unregistered non-empty module test directory: Modules/{$moduleName}/tests.";

                continue;
            }

            foreach ($files as $file) {
                if (! $this->isRegistered($file)) {
                    $issues[] = 'Module test file is outside phpunit.xml suites: '.$this->relativePath($file).'.';
                }
            }
        }

        sort($issues);

        return array_values(array_unique($issues));
    }

    public function assertOwnershipCurrent(): void
    {
        $issues = $this->ownershipIssues();

        if ($issues !== []) {
            throw new RuntimeException('Module test ownership is stale: '.implode(' ', $issues));
        }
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

    /**
     * @param  array<string, string>  $attributed
     * @param  list<string>  $issues
     */
    private function attributeDeclaredPath(array &$attributed, array &$issues, string $path, string $owner): void
    {
        $absolute = $this->absolutePath($path);

        if (! file_exists($absolute)) {
            $issues[] = "Stale ownership path: {$path}.";

            return;
        }

        $files = is_file($absolute) ? [$absolute] : $this->testFiles($absolute);
        if ($files === []) {
            $issues[] = "Ownership path contains no *Test.php files: {$path}.";

            return;
        }

        foreach ($files as $file) {
            $relative = $this->relativePath($file);
            if (! $this->isRegistered($file)) {
                $issues[] = "Ownership path is outside phpunit.xml suites: {$relative}.";

                continue;
            }

            if (isset($attributed[$relative])) {
                $issues[] = "Test ownership is duplicated: {$relative} ({$attributed[$relative]}; {$owner}).";

                continue;
            }

            $attributed[$relative] = $owner;
        }
    }

    /** @return list<string> */
    private function registeredTestFiles(): array
    {
        $files = [];

        foreach ($this->registeredPaths as $registered) {
            $absolute = $this->absolutePath($registered);
            if (! file_exists($absolute)) {
                continue;
            }

            foreach (is_file($absolute) ? [$absolute] : $this->testFiles($absolute) as $file) {
                $files[] = $this->relativePath($file);
            }
        }

        sort($files);

        return array_values(array_unique($files));
    }

    private function conventionalOwner(string $path): ?string
    {
        if (preg_match('#^tests/(?:Feature|Unit|Integration)/([^/]+)/#', $path, $match) === 1
            && $this->registry->hasModule($match[1])) {
            return $match[1];
        }

        if (preg_match('#^Modules/([^/]+)/tests/#', $path, $match) === 1
            && $this->registry->hasModule($match[1])) {
            return $match[1];
        }

        return null;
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
