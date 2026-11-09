<?php

declare(strict_types=1);

namespace Government\Tests\Feature;

use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Authorization\LocalMinistryAuthorization;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MinistryAzGuardGrantTest extends ServiceTestCase
{
    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_grants_from_local_staff_with_real_k1_and_owner_logins(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $accounts = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $account = $accounts[0];
        $verification = MinistryStaffVerification::factory()->approved()->create([
            'user_id' => $account, 'submitted_by' => $account, 'reviewed_by' => $accounts[1],
        ]);
        $staff = MinistryStaff::factory()->create([
            'user_id' => $account, 'verification_id' => $verification->id, 'ministry_id' => $verification->ministry_id,
        ]);
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $auth = app(MinistryAuthorization::class);
        $this->assertInstanceOf(LocalMinistryAuthorization::class, $auth);
        $allowed = $auth->withinContext(
            userId: $staff->user_id, panelId: 'gov', type: 'ministry', id: $staff->ministry_id,
            operation: fn (): bool => $auth->grants(userId: $staff->user_id, panelId: 'gov', permission: 'gov.schools.dashboard.view'),
        );
        $this->assertTrue($allowed);
        $this->assertNull($auth->lastException);
        $this->assertFalse($auth->isPlatformAdmin($staff->user_id));
        $this->assertFalse($auth->grants(userId: $staff->user_id, panelId: 'gov', permission: 'gov.schools.dashboard.view'));
        $outside = Ministry::factory()->create();
        $this->assertFalse($auth->withinContext(
            userId: $staff->user_id, panelId: 'gov', type: 'ministry', id: $outside->id,
            operation: fn (): bool => $auth->grants(userId: $staff->user_id, panelId: 'gov', permission: 'gov.schools.dashboard.view'),
        ));
        try {
            DB::transaction(function (): void {
                $id = CanonicalReferenceDouble::absent((string) Str::uuid7());
                MinistryStaffVerification::factory()->create(['user_id' => $id]);
            });
            $this->fail('K1 accepted an absent account.');
        } catch (QueryException $e) {
            $this->assertSame('23503', $e->errorInfo[0]);
        }

    }
}
