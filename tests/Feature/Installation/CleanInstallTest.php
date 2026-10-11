<?php

declare(strict_types=1);

use AzGuard\Context\AuthorizationContext;
use AzGuard\Context\AuthorizationContextManager;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Domain\Models\Country;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\Region;
use Identity\Domain\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Contracts\SchoolOnboarder;
use SchoolOrg\Domain\Models\School;

beforeEach(function (): void {
    $this->seed();
    $this->credentialPath = storage_path('bootstrap-credential');
    file_put_contents($this->credentialPath, bin2hex(random_bytes(20)));
    chmod($this->credentialPath, 0600);
    $this->bootstrapOptions = [
        '--admin-email' => 'owner@example.test',
        '--country' => 'RU',
        '--region' => 'RU-MOW',
        '--school-key' => 'school-a',
        '--credential-file' => $this->credentialPath,
    ];
});

it('keeps reference keys and operator changes on repeated seed', function (): void {
    $country = Country::query()->where('code', 'RU')->firstOrFail();
    $region = Region::query()->where('code', 'RU-MOW')->firstOrFail();
    $country->update(['is_active' => false]);
    SetScopeLevel::query()->where('key', 'school')->update(['is_active' => false]);

    $this->seed();

    expect(Country::query()->where('code', 'RU')->count())->toBe(1)
        ->and(Region::query()->where('code', 'RU-MOW')->count())->toBe(1)
        ->and(Country::query()->where('code', 'RU')->firstOrFail()->id)->toBe($country->id)
        ->and(Region::query()->where('code', 'RU-MOW')->firstOrFail()->id)->toBe($region->id)
        ->and(Country::query()->where('code', 'RU')->firstOrFail()->is_active)->toBeFalse();
    expect(SetScopeLevel::query()->where('key', 'school')->value('is_active'))->toBeFalse();
});

it('SC-ONBOARD-001 rolls back every fault point and retries without changing credential or school settings', function (): void {
    foreach (['admin', 'school'] as $fault) {
        expect(Artisan::call('edufy:bootstrap', $this->bootstrapOptions + ['--fail-after' => $fault]))->toBe(1);
        expect(User::query()->where('is_platform_admin', true)->count())->toBe(0);
        expect(School::query()->where('public_slug', 'school-a')->count())->toBe(0);
        expect(app(TenantContext::class)->runFor(TenantKey::platform(),
            fn () => AuditLog::query()->where('action', 'admin.school.create')->count(),
        ))->toBe(0);
    }

    $initialCredential = file_get_contents($this->credentialPath);
    expect(Artisan::call('edufy:bootstrap', $this->bootstrapOptions))->toBe(0);
    $admin = User::query()->where('email', 'owner@example.test')->firstOrFail();
    $school = School::query()->where('public_slug', 'school-a')->firstOrFail();
    $school->update(['settings' => ['operator' => 'retained']]);
    $passwordHash = $admin->password;

    file_put_contents($this->credentialPath, bin2hex(random_bytes(20)));
    chmod($this->credentialPath, 0600);
    expect(Artisan::call('edufy:bootstrap', $this->bootstrapOptions))->toBe(0);

    expect(User::query()->where('is_platform_admin', true)->count())->toBe(1)
        ->and(School::query()->where('public_slug', 'school-a')->count())->toBe(1)
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn () => AuditLog::query()->where('action', 'admin.school.create')->count()))->toBe(1)
        ->and($admin->fresh()->password)->toBe($passwordHash)
        ->and(Hash::check($initialCredential, $admin->fresh()->password))->toBeTrue()
        ->and($school->fresh()->settings)->toBe(['operator' => 'retained']);
});

it('rejects loose credential permissions and never promotes an existing account', function (): void {
    chmod($this->credentialPath, 0644);
    expect(Artisan::call('edufy:bootstrap', $this->bootstrapOptions))->toBe(1);
    expect(User::query()->where('is_platform_admin', true)->exists())->toBeFalse();

    chmod($this->credentialPath, 0600);
    $existing = User::factory()->create(['email' => 'owner@example.test', 'is_platform_admin' => false]);
    expect(Artisan::call('edufy:bootstrap', $this->bootstrapOptions))->toBe(1);
    expect($existing->fresh()->is_platform_admin)->toBeFalse();
    expect(School::query()->where('public_slug', 'school-a')->exists())->toBeFalse();
});

it('SC-ONBOARD-002 rejects an inactive or mismatched reference territory before admin creation', function (): void {
    expect(Artisan::call('edufy:bootstrap', array_replace($this->bootstrapOptions, ['--region' => 'KZ-ALM'])))->toBe(1);
    expect(User::query()->where('is_platform_admin', true)->exists())->toBeFalse();

    Country::query()->where('code', 'RU')->update(['is_active' => false]);
    expect(Artisan::call('edufy:bootstrap', $this->bootstrapOptions))->toBe(1);
    expect(User::query()->where('is_platform_admin', true)->exists())->toBeFalse();
});

it('SC-GOV-004 denies a ministerial actor and a platform admin in another country context', function (): void {
    expect(Artisan::call('edufy:bootstrap', $this->bootstrapOptions))->toBe(0);
    $admin = User::query()->where('email', 'owner@example.test')->firstOrFail();
    $official = User::factory()->create();
    $ministry = Ministry::factory()->create();
    MinistryStaff::factory()->create(['user_id' => $official->id, 'ministry_id' => $ministry->id]);

    $country = Country::query()->where('code', 'RU')->firstOrFail();
    $contexts = app(AuthorizationContextManager::class);
    $tenant = app(TenantContext::class);
    $onboarder = app(SchoolOnboarder::class);
    $contexts->set(new AuthorizationContext(panelId: 'admin', contextType: 'country', contextId: $country->id));
    try {
        $tenant->runFor(TenantKey::platform(), fn () => $onboarder->ensure(
            actorId: $official->id, countryCode: 'RU', regionCode: 'RU-MOW', schoolKey: 'school-b',
        ));
        test()->fail('Ministerial actor created a school.');
    } catch (AuthorizationException) {
        expect(School::query()->where('public_slug', 'school-b')->exists())->toBeFalse();
    }

    $contexts->set(new AuthorizationContext(panelId: 'admin', contextType: 'country', contextId: (string) Str::uuid()));
    try {
        $tenant->runFor(TenantKey::platform(), fn () => $onboarder->ensure(
            actorId: $admin->id, countryCode: 'RU', regionCode: 'RU-MOW', schoolKey: 'school-b',
        ));
        test()->fail('Cross-country context created a school.');
    } catch (AuthorizationException) {
        expect(School::query()->where('public_slug', 'school-b')->exists())->toBeFalse();
    } finally {
        $contexts->clear(panelId: 'admin');
    }
});
