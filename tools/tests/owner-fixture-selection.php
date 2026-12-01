<?php

declare(strict_types=1);

// Focused runner regression: real PHPUnit discovery of disposable tests, no app boot, database or gates.
require __DIR__.'/../bin/test';

use EdufyTools\TestRefusal;

use function EdufyTools\filteredOwnerBoundaryTests;
use function EdufyTools\ownerBoundaryFixtures;
use function EdufyTools\removeTree;
use function EdufyTools\root;

$phpunit = $argv[1] ?? root().'/tools/vendor/bin/phpunit';
if (! is_file($phpunit)) {
    fwrite(STDERR, "owner-fixture-selection: PHPUnit binary required (optional first argument)\n");
    exit(2);
}
$temporary = sys_get_temp_dir().'/edufy-owner-fixtures-'.bin2hex(random_bytes(8));
mkdir($temporary);
$passed = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$manifest = ['tests' => [
    ['class' => 'OwnerBoundaryTest', 'owners' => ['identity', 'school']],
    ['class' => 'Fixture\\Consumer\\OtherOwnerTest', 'owners' => ['files']],
]];
$command = [PHP_BINARY, realpath($phpunit), '--no-configuration', '--no-progress', '--no-results',
    $temporary.'/OwnerBoundaryTest.php', $temporary.'/PlainTest.php', $temporary.'/OtherOwnerTest.php'];
$select = static function (?string $filter, array $extra = []) use ($manifest, $command, $temporary): array {
    $arguments = $filter === null ? $command : [...$command, '--filter', $filter];

    return array_column(filteredOwnerBoundaryTests($manifest, [...$arguments, ...$extra], $temporary, getenv()), 'class');
};
$refuses = static function (callable $action, string $diagnostic, string $name) use ($expect): void {
    try {
        $action();
    } catch (TestRefusal $error) {
        $expect(str_contains($error->getMessage(), $diagnostic), $name);

        return;
    }
    throw new RuntimeException('FAIL '.$name.': discovery was accepted');
};

try {
    file_put_contents($temporary.'/OwnerBoundaryTest.php', <<<'PHP'
<?php
namespace Fixture\Consumer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

trait InheritedBoundaryMethods
{
    public function test_inherited_boundary(): void
    {
        throw new \RuntimeException('Discovery must not execute tests');
    }
}

final class OwnerBoundaryTest extends TestCase
{
    use InheritedBoundaryMethods;

    public function test_requires_owner(): void
    {
        throw new \RuntimeException('Discovery must not execute tests');
    }

    #[DataProvider('cases')]
    public function test_with_data(string $value): void
    {
        throw new \RuntimeException('Discovery must not execute tests');
    }

    public static function cases(): array
    {
        return ['named case' => ['value'], ['numeric zero'], ['numeric one'], ['numeric two']];
    }
}
PHP);
    foreach (['PlainTest' => 'test_plain', 'OtherOwnerTest' => 'test_other_owner'] as $class => $method) {
        file_put_contents($temporary.'/'.$class.'.php', '<?php namespace Fixture\\Consumer; final class '.$class
            .' extends \\PHPUnit\\Framework\\TestCase { public function '.$method
            .'(): void { throw new \\RuntimeException("Discovery must not execute tests"); } }');
    }
    $owner = ['OwnerBoundaryTest'];
    foreach ([
        'method-only' => 'test_requires_owner',
        'class::method' => 'OwnerBoundaryTest::test_requires_owner$',
        'FQCN and anchors' => '/^Fixture\\\\Consumer\\\\OwnerBoundaryTest::test_requires_owner$/',
        'method lookahead' => '/::(?=test_requires_owner$)test_.*/',
        'delimited regex modifier' => '~ownerboundarytest::TEST_REQUIRES_OWNER$~i',
        'implicit case-insensitivity' => 'ownerboundarytest::TEST_REQUIRES_OWNER$',
        'inherited trait method' => 'test_inherited_boundary',
        'named dataset shortcut' => 'test_with_data@named case',
        'numeric dataset shortcut' => 'test_with_data#1',
        'dataset range' => 'test_with_data#1-2',
        'dataset regex' => '/::test_with_data with data set "named case"$/',
        'dataset name only' => 'named case',
    ] as $name => $filter) {
        $actual = $select($filter);
        $expect($actual === $owner, $name.' selects the required owners: '.json_encode($actual));
    }
    $expect($select('OwnerBoundaryTest') === $owner, 'ordinary class filter does not select unrelated owner fixtures');
    $expect($select('PlainTest') === [], 'ordinary class filter without owners stays database-fixture free');
    $expect($select('/^test_requires_owner$/') === [], 'anchors retain PHPUnit full-name semantics');
    $expect($select('OtherOwnerTest::test_other_owner') === ['Fixture\\Consumer\\OtherOwnerTest'], 'FQCN manifest entry selects its owners');
    $expect($select('OwnerBoundaryTest|OtherOwnerTest') === array_column($manifest['tests'], 'class'), 'alternation selects both owner sets');
    $expect($select('^(?!.*OwnerBoundaryTest)') === ['Fixture\\Consumer\\OtherOwnerTest'], 'negative lookahead excludes only the named owner class');
    $expect($select('does_not_exist') === [], 'valid empty selection has no fixtures');
    $expect($select(null) === array_column($manifest['tests'], 'class'), 'unfiltered discovery selects all declared owners');
    $storages = $owners = [];
    $expect(ownerBoundaryFixtures($manifest, [], [], [], 'school', $storages, $owners) === [] && $storages === [] && $owners === [],
        'empty fixture selection returns before any database or storage access');

    // Failed discovery must not fall back to the successful XML left by the preceding selection.
    $refuses(fn () => $select('test_requires_owner', ['--unknown-owner-fixture-option']), 'discovery failed', 'CLI failure refuses despite stale XML');
    $expect(! is_file($temporary.'/owner-fixture-tests.xml'), 'stale discovery file is removed before invoking PHPUnit');
    file_put_contents($temporary.'/BrokenProviderTest.php', <<<'PHP'
<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
final class BrokenProviderTest extends TestCase
{
    #[DataProvider('broken')]
    public function test_broken(string $value): void {}
    public static function broken(): array { throw new RuntimeException('Provider discovery failed'); }
}
PHP);
    $refuses(fn () => $select('test_requires_owner', [$temporary.'/BrokenProviderTest.php']), 'discovery failed', 'partial discovery with a broken provider refuses');

    // A successful child with an absent or unrecognized list is equally unsafe.
    file_put_contents($temporary.'/fake-list.php', <<<'PHP'
<?php
$file = $argv[array_search('--list-tests-xml', $argv, true) + 1];
if (isset($argv[1]) && $argv[1] !== 'missing') file_put_contents($file, $argv[1]);
PHP);
    foreach (['missing', '<broken', '<testSuite><tests/></testSuite>',
        '<testSuite xmlns="https://xml.phpunit.de/testSuite"/>',
        '<testSuite xmlns="https://xml.phpunit.de/testSuite"><tests><unknown/></tests></testSuite>',
        '<testSuite xmlns="https://xml.phpunit.de/testSuite"><tests><testClass name="OwnerBoundaryTest"/></tests></testSuite>',
    ] as $index => $xml) {
        $refuses(fn () => filteredOwnerBoundaryTests($manifest, [PHP_BINARY, $temporary.'/fake-list.php', $xml], $temporary, getenv()),
            'discovery', 'missing or invalid discovery list '.$index.' refuses');
    }
    $ambiguous = '<testSuite xmlns="https://xml.phpunit.de/testSuite"><tests>'
        .'<testClass name="First\\OwnerBoundaryTest"><testMethod name="test_first"/></testClass>'
        .'<testClass name="Second\\OwnerBoundaryTest"><testMethod name="test_second"/></testClass>'
        .'</tests></testSuite>';
    $refuses(fn () => filteredOwnerBoundaryTests($manifest, [PHP_BINARY, $temporary.'/fake-list.php', $ambiguous], $temporary, getenv()),
        'Ambiguous owner fixture class', 'ambiguous short class name refuses and asks for FQCN');
    echo "owner-fixture-selection: {$passed} checks passed (no database)\n";
} finally {
    removeTree($temporary);
}
