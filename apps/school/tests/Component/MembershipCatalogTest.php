<?php

declare(strict_types=1);

namespace Tests\Component;

use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Application\Ports\Identity\SchoolMembershipReader;
use SchoolOrg\Domain\Models\School;

final class MembershipCatalogTest extends ServiceTestCase
{
    public function test_local_membership_catalog_with_real_k1_and_school_runtime(): void
    {
        $accounts = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $own = School::factory()->create();
        $foreign = School::factory()->create();
        $this->assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $tenant = app(TenantContext::class);
        $tenant->runFor(new TenantKey('school', $own->id), function () use ($accounts, $own, $foreign): void {
            SchoolStaff::factory()->create(['user_id' => $accounts[0], 'school_id' => $own->id, 'position' => 'Director']);
            $reader = app(SchoolMembershipReader::class);
            $this->assertSame([$own->id], $reader->schoolIds($accounts[0]));
            $this->assertSame([], $reader->schoolIds($accounts[1]));
            $this->assertSame(['director'], $reader->inSchool($accounts[0], $own->id)->positions);
            $this->assertSame([], $reader->inSchool($accounts[1], $own->id)->positions);
            $this->expectException(LogicException::class);
            $reader->inSchool($accounts[0], $foreign->id);
        });
    }
}
