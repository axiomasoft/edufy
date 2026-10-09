<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Isolation;

use Edufy\Testing\AssertsRunIsolation;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A4.2: Government runs in its own service on its own run resources, without any school module.
 * Run: TEST_RUN_ID=<id> tools/bin/test module Government --suite application|integration
 */
final class GovernmentRunsAloneTest extends ServiceTestCase
{
    use AssertsRunIsolation;
    use RefreshDatabase;

    #[Test]
    public function only_government_is_composed(): void
    {
        self::assertSame(['Government'], $this->registeredModules());
    }

    #[Test]
    public function school_code_is_not_loadable(): void
    {
        $this->assertServicesNotLoadable('school');
    }

    #[Test]
    public function the_run_database_holds_only_the_government_schema(): void
    {
        $tables = $this->assertInstalledTablesBelongTo(['Government']);

        self::assertArrayHasKey('Government', $tables['owned']);
    }
}
