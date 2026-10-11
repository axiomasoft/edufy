<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Tenancy;

use Edufy\Kernel\Settings\ScopeAncestryLeases;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\Test;

final class TerritoryAncestryGuardTest extends ServiceTestCase
{
    use RefreshDatabase;

    #[Test]
    public function ancestry_guard_rejects_bulk_qualified_aliased_and_region_updates(): void
    {
        app(ScopeAncestryLeases::class)->register(self::class, 'org_regions', 'region', ['country_id']);
        $country = (string) Str::uuid();
        $school = (string) Str::uuid();
        foreach ([
            'UPDATE org_regions SET country_id = ? WHERE country_id = ?',
            'UPDATE public.org_schools SET country_id = ? WHERE id = ?',
            'UPDATE org_schools AS s SET country_id = ? WHERE s.id = ?',
            'UPDATE org_schools SET country_id = ? WHERE id = ? OR id = ?',
        ] as $sql) {
            try {
                DB::transaction(function () use ($sql, $country, $school): void {
                    DB::statement($sql, [$country, $school, $school]);
                });
                $this->fail('Unsafe ancestry SQL was allowed: '.$sql);
            } catch (LogicException $exception) {
                $this->assertStringContainsString('ancestry', $exception->getMessage());
            }
        }
    }
}
