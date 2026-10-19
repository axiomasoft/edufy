<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Contracts\ContractCatalog;
use PHPUnit\Framework\TestCase;

abstract class WireTestCase extends TestCase
{
    protected static function contractsDir(): string
    {
        return dirname(__DIR__, 3).'/contracts';
    }

    protected static function catalog(): ContractCatalog
    {
        return new ContractCatalog(self::contractsDir());
    }

    protected function runDir(string $suffix): string
    {
        $run = getenv('TEST_RUN_ID');
        if (! is_string($run) || preg_match('/^[a-z0-9][a-z0-9_]{2,40}$/D', $run) !== 1) {
            self::fail('TEST_RUN_ID (^[a-z0-9][a-z0-9_]{2,40}$) is required: wire tests write only to a run-owned temp dir.');
        }

        return sys_get_temp_dir()."/edufy-wire-{$run}/{$suffix}-".bin2hex(random_bytes(4));
    }

    protected static function uuid(int $n): string
    {
        return sprintf('01920000-0000-7000-8000-%012d', $n);
    }
}
