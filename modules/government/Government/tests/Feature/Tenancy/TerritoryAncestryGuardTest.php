<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Tenancy;

use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** The former SchoolOrg region scenario belongs to the Government table owner. */
final class TerritoryAncestryGuardTest extends ServiceTestCase
{
    use RefreshDatabase;

    public function test_raw_region_ancestry_update_is_denied(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ancestry');
        DB::statement('UPDATE org_regions SET country_id = ? WHERE country_id = ?', [(string) Str::uuid(), (string) Str::uuid()]);
    }
}
