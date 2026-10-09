<?php

declare(strict_types=1);

namespace Tests\Support;

use Edufy\Testing\TestResourceGuard as Guard;
use Illuminate\Foundation\Application;
use RuntimeException;

require_once dirname(__DIR__, 2).'/packages/testing/src/TestResourceGuard.php';

/**
 * Legacy root adapter over the chassis guard (edufy/testing). Keeps the historical
 * call sites (scripts/test-*.php, tests/bootstrap) unchanged; the root application
 * additionally requires the fake messenger driver and the s3 disk to stay local.
 * The A1 named legacy composition (TEST_LEGACY_COMPOSITION) is retired: the P0
 * baseline runs at 94bae3c5 with its own guard (tools/bin/legacy-baseline).
 */
final class TestResourceGuard
{
    private const ROOT_DISKS = ['testing', 'local', 'public', 's3'];

    public static function runId(): string
    {
        return Guard::runId();
    }

    public static function databaseName(): string
    {
        return Guard::databaseName();
    }

    public static function storageRoot(): string
    {
        Guard::useBasePath(dirname(__DIR__, 2));

        return Guard::storageRoot();
    }

    public static function configure(): void
    {
        self::refuseLegacyComposition();
        Guard::configure(dirname(__DIR__, 2), ['MESSENGER_DRIVER' => 'fake']);
    }

    public static function assertSafe(Application $app): void
    {
        self::refuseLegacyComposition();
        Guard::useBasePath(dirname(__DIR__, 2));
        Guard::assertSafe($app, ['messenger.driver' => 'fake'], self::ROOT_DISKS);
    }

    public static function assertDatabaseIdentity(object $actual, string $expectedLogin): void
    {
        Guard::assertDatabaseIdentity($actual, $expectedLogin);
    }

    private static function refuseLegacyComposition(): void
    {
        if (getenv('TEST_LEGACY_COMPOSITION') !== false) {
            throw new RuntimeException('TEST_LEGACY_COMPOSITION is retired (A2.1); run the legacy baseline through tools/bin/legacy-baseline at its pinned revision.');
        }
    }
}
