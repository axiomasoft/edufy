<?php

declare(strict_types=1);

use Billing\Application\Reservations\ReservationRejected;
use Billing\Application\Reservations\ReserveCredits;
use Billing\Contracts\CreditAccountAuthorityPort;
use Billing\Domain\Models\CreditAccount;
use Billing\Tests\Support\BillingPolicy;
use Billing\Tests\Support\SyntheticCreditAccountAuthority;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    BillingPolicy::forPlatform();
});

it('binds UnavailableCreditAccountAuthority by default in BillingServiceProvider as a fail-closed Billium stub', function (): void {
    $port = app(CreditAccountAuthorityPort::class);

    expect( fn () => $port->authorizeHolderOperation('school', 'cred-1', (string) Str::uuid7(), null, 'resolve'))
        ->toThrow(CapabilityUnavailable::class);
});

it('refuses ambiguous school holder accounts in ReserveCredits and supports synthetic Billium stub resolution', function (): void {
    $schoolId = (string) Str::uuid7();

    [$first, $second] = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($schoolId): array {
        return [
            CreditAccount::factory()->create(['holder_type' => 'org_schools', 'holder_id' => $schoolId, 'balance' => '50.0000']),
            CreditAccount::factory()->create(['holder_type' => 'SchoolOrg\\Domain\\Models\\School', 'holder_id' => $schoolId, 'balance' => '50.0000']),
        ];
    });

    // Existing ReserveCredits refuses ambiguous school holder aliases rather than picking the first row.
    try {
        app(TenantContext::class)->runFor(
            TenantKey::platform(),
            fn () => app(ReserveCredits::class)->reserve('ai', (string) Str::uuid7(), hash('sha256', 'ambiguous'), 'school:'.$schoolId, 1000, 'ai.run_execution', 60),
        );
        $this->fail('Expected ReservationRejected with commerce.account_ambiguous.');
    } catch (ReservationRejected $e) {
        expect($e->reason)->toBe('commerce.account_ambiguous');
    }

    // Synthetic Billium stub also refuses ambiguity until a canonical account is designated.
    $stub = new SyntheticCreditAccountAuthority;
    app()->instance(CreditAccountAuthorityPort::class, $stub);

    $denied = app(CreditAccountAuthorityPort::class)->resolveCanonicalAccount($schoolId, [$first->id, $second->id]);
    expect($denied->allowed)->toBeFalse()
        ->and($denied->reason)->toBe('commerce.account_ambiguous');

    $stub->designateCanonicalAccount($schoolId, $first->id);
    $allowed = app(CreditAccountAuthorityPort::class)->resolveCanonicalAccount($schoolId, [$first->id, $second->id]);
    expect($allowed->allowed)->toBeTrue()
        ->and($allowed->canonicalAccountId)->toBe($first->id);
});
