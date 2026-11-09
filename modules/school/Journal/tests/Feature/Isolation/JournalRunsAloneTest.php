<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Isolation;

use Edufy\Testing\AssertsRunIsolation;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Journal runs in its own service (school) on its own run resources, without government, commerce or ai code.
 *   application — chassis + Journal + its declared closure (SchoolOrg, Contingent, Timetable) only; Analytics absent;
 *   integration — the whole school service on the real school schema with the local foreign keys installed (V3).
 * Run: TEST_RUN_ID=<id> tools/bin/test module Journal --suite application|integration
 */
final class JournalRunsAloneTest extends ServiceTestCase
{
    use AssertsRunIsolation;
    use RefreshDatabase;

    private const CLOSURE = ['Contingent', 'Journal', 'SchoolOrg', 'Timetable'];

    #[Test]
    public function only_the_module_closure_or_the_whole_school_service_is_composed(): void
    {
        $expected = $this->isNarrowedComposition() ? self::CLOSURE : ['Analytics', 'Clubs', 'Contingent', 'Journal', 'SchoolOrg', 'Timetable'];

        self::assertSame($expected, $this->registeredModules());
    }

    #[Test]
    public function government_commerce_and_ai_code_is_not_loadable(): void
    {
        $this->assertServicesNotLoadable('government', 'commerce', 'ai');
    }

    #[Test]
    public function the_run_database_holds_only_the_composed_modules_of_the_school_schema(): void
    {
        $modules = $this->isNarrowedComposition() ? self::CLOSURE : $this->registeredModules();
        $tables = $this->assertInstalledTablesBelongTo($modules);

        self::assertArrayHasKey('Journal', $tables['owned']);
        if ($this->isNarrowedComposition()) {
            self::assertArrayNotHasKey('Analytics', $tables['owned']);
        }
    }

    #[Test]
    public function journal_tables_reference_schoolorg_and_contingent_through_real_foreign_keys(): void
    {
        self::assertNotSame([], $this->foreignKeysBetween(['Journal'], ['SchoolOrg']), 'no Journal -> SchoolOrg foreign key');
        self::assertNotSame([], $this->foreignKeysBetween(['Journal'], ['Contingent']), 'no Journal -> Contingent foreign key');
    }
}
