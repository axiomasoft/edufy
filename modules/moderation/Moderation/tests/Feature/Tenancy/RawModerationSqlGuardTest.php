<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Moderation\Domain\Models\PrescreenVerdict;
use Moderation\Domain\Models\Report;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * C5.1 Done (b): the runtime tenant SQL guard is active in the moderation service on its own school carriers
 * (mod_reports, mod_prescreen_verdicts). Raw SQL and query builder outside the owner exemption allowlist are denied,
 * scoped Eloquent never reads another school. Component counterpart: ServiceComponentTestCase
 * test_tenant_sql_guard_denies_raw_and_foreign_school_sql (apps/moderation).
 * Run: TEST_RUN_ID=<id> tools/bin/test module Moderation --suite application|integration
 */
final class RawModerationSqlGuardTest extends TestCase
{
    use RefreshDatabase;

    private const SCHOOL_A = '01920000-0000-7000-8000-0000000000a1';

    private const SCHOOL_B = '01920000-0000-7000-8000-0000000000b2';

    #[Test]
    public function raw_select_of_a_moderation_school_carrier_without_tenant_context_is_denied(): void
    {
        $this->expectException(LogicException::class);

        DB::select('select * from mod_reports');
    }

    #[Test]
    public function raw_and_query_builder_access_inside_a_school_context_is_denied(): void
    {
        $denied = [];
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL_A), function () use (&$denied): void {
            foreach ([fn () => DB::select('select * from mod_reports where school_id = ?', [self::SCHOOL_A]),
                fn () => DB::table('mod_reports')->where('school_id', self::SCHOOL_A)->count(),
                fn () => DB::select('select * from mod_prescreen_verdicts where school_id = ?', [self::SCHOOL_B]),
                fn () => DB::table('mod_prescreen_verdicts')->update(['status' => 'revoked'])] as $statement) {
                try {
                    $statement();
                } catch (LogicException $e) {
                    $denied[] = $e->getMessage();
                }
            }
        });

        self::assertSame(array_fill(0, 4, 'Raw-доступ к школьному носителю вне allowlist запрещён.'), $denied);
    }

    #[Test]
    public function scoped_eloquent_reads_its_own_school_and_never_another_one(): void
    {
        $tenant = app(TenantContext::class);
        $tenant->runFor(new TenantKey('school', self::SCHOOL_B), fn () => Report::factory()->create(['school_id' => self::SCHOOL_B]));

        self::assertSame(0, $tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn (): int => Report::query()->count()));
        self::assertSame(0, $tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn (): int => PrescreenVerdict::query()->count()));
        $this->expectException(LogicException::class);
        $tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn (): int => Report::query()->where('mod_reports.school_id', self::SCHOOL_B)->count());
    }
}
