<?php

declare(strict_types=1);

// school half of the former root tests/Feature/Installation/CleanInstallTest.php (SC-ONBOARD-001/002,
// SC-GOV-004) against the owner command school:onboard. Territory and creation authority are this module's own
// consumer ports (Government territory reader, Identity creation authorizer), so the test
// binds them to in-test doubles instead of other services' classes.

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Application\Ports\Government\TerritoryReader;
use SchoolOrg\Application\Ports\Government\TerritorySelection;
use SchoolOrg\Application\Ports\Identity\SchoolCreationAuthorizer;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->countryId = (string) Str::uuid7();
    $this->regionId = (string) Str::uuid7();
    $this->adminId = (string) Str::uuid7();
    $this->initialTransactionLevel = DB::transactionLevel();
    $test = $this;
    app()->instance(TerritoryReader::class, new class($test) implements TerritoryReader
    {
        public function __construct(private object $test) {}

        public function activePair(string $countryCode, string $regionCode): ?TerritorySelection
        {
            expect(DB::transactionLevel())->toBe($this->test->initialTransactionLevel);

            return $countryCode === 'RU' && $regionCode === 'RU-MOW'
                ? new TerritorySelection(countryId: $this->test->countryId, regionId: $this->test->regionId, countryCode: 'RU', regionCode: 'RU-MOW')
                : null;
        }
    });
    app()->instance(SchoolCreationAuthorizer::class, new class($test) implements SchoolCreationAuthorizer
    {
        public function __construct(private object $test) {}

        public function assertAllowed(string $actorId, string $countryId): void
        {
            expect(DB::transactionLevel())->toBe($this->test->initialTransactionLevel);

            if ($actorId !== $this->test->adminId || $countryId !== $this->test->countryId) {
                throw new AuthorizationException('Actor may not create a school in this country.');
            }
        }
    });
    $this->options = ['--actor-id' => $this->adminId, '--country' => 'RU', '--region' => 'RU-MOW', '--school-key' => 'school-a'];
});

it('SC-ONBOARD-001 rolls back the school fault point and a retry never rewrites the school', function (): void {
    expect(Artisan::call('school:onboard', $this->options + ['--fail-after' => 'school']))->toBe(1)
        ->and(Artisan::output())->toContain('Injected fault after school.')
        ->and(School::query()->where('public_slug', 'school-a')->count())->toBe(0);

    expect(Artisan::call('school:onboard', $this->options))->toBe(0);
    $school = School::query()->where('public_slug', 'school-a')->firstOrFail();
    expect(Artisan::output())->toContain('school_id='.$school->id);
    $school->update(['settings' => ['operator' => 'retained']]);

    expect(Artisan::call('school:onboard', $this->options))->toBe(0)
        ->and(School::query()->where('public_slug', 'school-a')->count())->toBe(1)
        ->and($school->fresh()->settings)->toBe(['operator' => 'retained']);
});

it('SC-ONBOARD-002 rejects an unknown or inactive reference territory', function (): void {
    expect(Artisan::call('school:onboard', array_replace($this->options, ['--region' => 'KZ-ALM'])))->toBe(1)
        ->and(School::query()->exists())->toBeFalse();
});

it('SC-GOV-004 denies an actor without creation authority', function (): void {
    expect(Artisan::call('school:onboard', array_replace($this->options, ['--actor-id' => (string) Str::uuid7()])))->toBe(1)
        ->and(School::query()->exists())->toBeFalse();
});
