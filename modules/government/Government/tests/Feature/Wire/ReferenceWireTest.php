<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Wire;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\WireKernel;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\Country;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\Region;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * government.territories.read and government.jurisdictions.read served by the owner over its own
 * tables (no school provider, no PII). Jurisdiction answers come from Government history, scoped to that school.
 */
final class ReferenceWireTest extends ServiceTestCase
{
    private string $secret = 'government-reference-wire-secret-32b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        config()->set('government.wire.credentials', [[
            'caller' => 'school', 'sha256' => hash('sha256', $this->secret),
            'operations' => ['government.territories.read', 'government.jurisdictions.read'], 'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_resolves_only_an_active_territory_pair(): void
    {
        [$country, $region, $inactive] = app(TenantContext::class)->runFor(TenantKey::platform(), function (): array {
            $country = Country::factory()->create(['code' => 'KZ', 'is_active' => true]);

            return [$country, Region::factory()->create(['country_id' => $country->id, 'code' => 'ALA', 'is_active' => true]),
                Region::factory()->create(['country_id' => $country->id, 'code' => 'OLD', 'is_active' => false])];
        });

        $hit = $this->wire('territories/read', ['type' => 'platform', 'owner' => 'government', 'id' => null, 'purpose' => 'school.territory.select'], ['country_code' => 'KZ', 'region_code' => 'ALA']);
        $this->assertSame(200, $hit->status(), (string) $hit->getContent());
        $this->assertSame(['country_id' => $country->id, 'region_id' => $region->id, 'country_code' => 'KZ', 'region_code' => 'ALA'], $hit->json('data.result'));
        $this->assertNull($this->wire('territories/read', ['type' => 'platform', 'owner' => 'government', 'id' => null, 'purpose' => 'school.territory.select'], ['country_code' => 'KZ', 'region_code' => $inactive->code])->json('data.result'));
        $this->assertNull($this->wire('territories/read', ['type' => 'platform', 'owner' => 'government', 'id' => null, 'purpose' => 'school.territory.select'], ['country_code' => 'XX', 'region_code' => 'ALA'])->json('data.result'));
        $this->assertSame(403, $this->wire('territories/read', ['type' => 'school', 'owner' => 'government', 'id' => (string) Str::uuid7(), 'purpose' => 'school.territory.select'], ['country_code' => 'KZ', 'region_code' => 'ALA'])->status());
    }

    public function test_reads_the_current_authority_and_revision_for_that_school_only(): void
    {
        $school = (string) Str::uuid7();
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        [$a, $b] = [Ministry::factory()->create()->id, Ministry::factory()->create()->id];
        $scope = ['type' => 'school', 'owner' => 'government', 'id' => $school, 'purpose' => 'school.jurisdiction.read'];

        $this->assertSame(['authority_id' => null, 'revision' => 0], $this->wire('jurisdictions/read', $scope, ['school_id' => $school])->json('data.result'));
        foreach ([[$a, '2026-01-01'], [$b, '2026-06-01']] as [$ministry, $from]) {
            app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ChangeSchoolJurisdiction::class)
                ->execute(schoolId: $school, newMinistryId: $ministry, actorId: $actor, effectiveFrom: $from));
        }
        $this->assertSame(['authority_id' => $b, 'revision' => 2], $this->wire('jurisdictions/read', $scope, ['school_id' => $school])->json('data.result'));
        $this->assertSame(403, $this->wire('jurisdictions/read', [...$scope, 'id' => (string) Str::uuid7()], ['school_id' => $school])->status());
    }

    public function test_rejects_a_foreign_scope_owner_for_both_reference_operations(): void
    {
        $school = (string) Str::uuid7();
        $this->assertSame(403, $this->wire('territories/read', [
            'type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'school.territory.select',
        ], ['country_code' => 'KZ', 'region_code' => 'ALA'])->status());
        $this->assertSame(403, $this->wire('jurisdictions/read', [
            'type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'school.jurisdiction.read',
        ], ['school_id' => $school])->status());
    }

    public function test_future_jurisdiction_takes_effect_only_on_its_first_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-14 12:00:00 UTC'));
        $school = (string) Str::uuid7();
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        [$a, $b] = [Ministry::factory()->create()->id, Ministry::factory()->create()->id];
        $scope = ['type' => 'school', 'owner' => 'government', 'id' => $school, 'purpose' => 'school.jurisdiction.read'];
        foreach ([[$a, '2026-11-01'], [$b, '2026-11-15']] as [$ministry, $from]) {
            app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ChangeSchoolJurisdiction::class)
                ->execute(schoolId: $school, newMinistryId: $ministry, actorId: $actor, effectiveFrom: $from));
        }
        $this->assertSame(['authority_id' => $a, 'revision' => 2], $this->wire('jurisdictions/read', $scope, ['school_id' => $school])->json('data.result'));
        $this->travelTo(CarbonImmutable::parse('2026-11-15 00:00:00 UTC'));
        $this->assertSame(['authority_id' => $b, 'revision' => 2], $this->wire('jurisdictions/read', $scope, ['school_id' => $school])->json('data.result'));
    }

    /**
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $payload
     */
    private function wire(string $path, array $scope, array $payload): TestResponse
    {
        return $this->withToken($this->secret)->postJson('/internal/v1/'.$path, [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
            'actor_credential' => null, 'scope' => $scope, 'reason' => null, 'payload' => $payload,
        ]);
    }
}
