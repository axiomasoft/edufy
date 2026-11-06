<?php

declare(strict_types=1);

use AgenTools\Schema\Canonicalizer;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\RunId;
use AgenToolsPlatform\Core\Common\TurnId;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Context\ContextTarget;
use AgenToolsPlatform\Core\Context\ReadContextCompiler;
use AiCore\Infrastructure\AgenTools\SdkCanonicalJson;
use AiCore\Tests\Support\AgenToolsContextFixture;
use Composer\InstalledVersions;

$loader = require $argv[1];
require_once __DIR__.'/../Support/AgenToolsContextFixture.php';
if (InstalledVersions::isInstalled('phpunit/phpunit')) {
    throw new RuntimeException('Qualification requires an isolated no-dev vendor.');
}
foreach (array_keys($loader->getPrefixesPsr4()) as $prefix) {
    if (str_starts_with($prefix, 'AgenTools\\Reference\\') || str_starts_with($prefix, 'AgenTools\\TestKit\\')) {
        throw new RuntimeException('No-dev consumer must not autoload SDK reference/testkit classes.');
    }
}
$hasher = new CanonicalHasher(new SdkCanonicalJson(new Canonicalizer));
$facts = new AgenToolsContextFixture;
$context = AgenToolsContextFixture::context();
$compiler = new ReadContextCompiler($facts, $hasher, $facts);
$now = new UtcInstant('2026-11-04T15:00:00Z');
$plan = $compiler->buildPlan($context, new TurnId($context->identity->tenant, 'turn'), new RunId($context->identity->tenant, 'run'),
    AgenToolsContextFixture::bundle($hasher), AgenToolsContextFixture::blocks($hasher), $now);
$target = new ContextTarget(new Ref($context->identity->tenant, 'fixture-deployment'), 4096, 128, 0, 128);
$compiled = $compiler->finalize($plan, $target, AgenToolsContextFixture::counter($target->deployment), $now);
$compiled->assertIntegrity($context, $hasher);
if (! str_contains($compiled->rendered, '[policy:policy]') || ! str_contains($compiled->rendered, '[input:untrusted]')) {
    throw new RuntimeException('Actual compiler omitted mandatory sections.');
}
$result = ['status' => 'passed', 'core' => InstalledVersions::getPrettyVersion('agentools/platform-core'),
    'sdk' => InstalledVersions::getPrettyVersion('agentools/sdk'), 'laravel' => InstalledVersions::getPrettyVersion('laravel/framework'),
    'core_compiler_sha256' => hash_file('sha256', (new ReflectionClass(ReadContextCompiler::class))->getFileName()),
    'fixture_policy' => true, 'live_provider' => false, 'managed_runtime' => false];
$encoded = json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
if (isset($argv[2])) {
    if (file_exists($argv[2]) || file_put_contents($argv[2], $encoded, LOCK_EX) === false) {
        throw new RuntimeException('No-dev receipt path must be new and writable.');
    }
}
echo $encoded;
