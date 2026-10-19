<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use SchoolOrg\Domain\Models\SchoolClass;

/**
 * Review A F1 / owner decision R1 (2026-10-09): the generic tenant SQL guard of packages/runtime is active in the school
 * service on its own school carrier (org_classes, owner SchoolOrg). Before R1 the guard was registered only in
 * apps/platform and these raw statements ran unchecked.
 * Run: TEST_RUN_ID=<id> tools/bin/test module SchoolOrg --suite application|integration
 */
final class RawSchoolSqlGuardTest extends ServiceTestCase
{
    use RefreshDatabase;

    private const SCHOOL_A = '01920000-0000-7000-8000-0000000000a1';

    private const SCHOOL_B = '01920000-0000-7000-8000-0000000000b2';

    #[Test]
    public function raw_select_of_a_school_carrier_without_tenant_context_is_denied(): void
    {
        $this->expectException(LogicException::class);

        DB::select('select * from org_classes');
    }

    #[Test]
    public function raw_and_query_builder_access_inside_a_school_context_is_denied(): void
    {
        $denied = [];
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL_A), function () use (&$denied): void {
            foreach ([fn () => DB::select('select * from org_classes where school_id = ?', [self::SCHOOL_A]),
                fn () => DB::table('org_classes')->where('school_id', self::SCHOOL_A)->count()] as $statement) {
                try {
                    $statement();
                } catch (LogicException $e) {
                    $denied[] = $e->getMessage();
                }
            }
        });

        self::assertSame(array_fill(0, 2, 'Raw-доступ к школьному носителю вне allowlist запрещён.'), $denied);
    }

    #[Test]
    public function scoped_eloquent_reads_its_own_school_and_never_another_one(): void
    {
        $tenant = app(TenantContext::class);

        self::assertSame(0, $tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn (): int => SchoolClass::query()->count()));
        $this->expectException(LogicException::class);
        $tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn (): int => SchoolClass::query()->where('org_classes.school_id', self::SCHOOL_B)->count());
    }
}
