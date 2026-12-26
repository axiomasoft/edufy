<?php

declare(strict_types=1);

use Billing\Contracts\CreditAccountAuthorityDecision;
use Billing\Contracts\SchoolPortalEntitlementPort;
use Billing\Infrastructure\Unavailable\Domain\UnavailableCreditAccountAuthority;
use Billing\Tests\Support\SyntheticCreditAccountAuthority;
use Billing\Tests\Unit\Cutover\SchoolPortalAuthorityFixture;
use Billing\Tests\Unit\Cutover\SchoolPortalCatalogConnection;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Marketplace\Infrastructure\Commerz\SchoolPortalProvisioner;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tariffler\Core\Access\UnavailableAuthorityVerifier;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\Ref;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;

it('fails closed on the default UnavailableCreditAccountAuthority stub until external Billium is connected', function (): void {
    $stub = new UnavailableCreditAccountAuthority;

    foreach ([
        fn () => $stub->authorizeHolderOperation('school', 'cred-1', 'school-1', 'acc-1', 'ledger.read'),
        fn () => $stub->authorizeBoundedRecovery('ai', 'op-1', 'res-1', 'acc-1', 'capture', 100),
        fn () => $stub->resolveCanonicalAccount('school-1', ['acc-1', 'acc-2']),
        fn () => $stub->schoolBillingStatus('school-1', '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z'),
    ] as $call) {
        try {
            $call();
            $this->fail('Expected CapabilityUnavailable to be thrown by UnavailableCreditAccountAuthority.');
        } catch (CapabilityUnavailable $e) {
            expect($e->owner)->toBe('commerce')
                ->and($e->reason)->toBe('billium_integration_pending');
        }
    }
});

it('enforces holder authority, bounded recovery, and ambiguity refusal on the synthetic Billium stub', function (): void {
    $stub = new SyntheticCreditAccountAuthority;
    $schoolA = '0195f3c0-0000-7000-8000-000000000001';
    $schoolB = '0195f3c0-0000-7000-8000-000000000002';
    $accountA = '0195f3c0-0000-7000-8000-000000000011';
    $accountB = '0195f3c0-0000-7000-8000-000000000022';

    $stub->grantCredential('cred-school-a', $schoolA, $accountA, ['resolve', 'ledger.read', 'reserve'], false, 5000);
    $stub->grantCredential('cred-revoked', $schoolA, $accountA, ['resolve', 'ledger.read', 'reserve'], true, 5000);

    // Null credential rejected (service-only baseline is not holder authority).
    $nullDecision = $stub->authorizeHolderOperation('school', null, $schoolA, $accountA, 'ledger.read');
    expect($nullDecision)->toBeInstanceOf(CreditAccountAuthorityDecision::class)
        ->and($nullDecision->allowed)->toBeFalse()
        ->and($nullDecision->reason)->toBe('billium.null_credential_not_holder_authority');

    // Foreign school / account mismatch rejected even with valid credential for school A.
    $mismatchSchool = $stub->authorizeHolderOperation('school', 'cred-school-a', $schoolB, $accountB, 'ledger.read');
    expect($mismatchSchool->allowed)->toBeFalse()
        ->and($mismatchSchool->reason)->toBe('billium.school_scope_mismatch');

    $mismatchAccount = $stub->authorizeHolderOperation('school', 'cred-school-a', $schoolA, $accountB, 'ledger.read');
    expect($mismatchAccount->allowed)->toBeFalse()
        ->and($mismatchAccount->reason)->toBe('billium.account_holder_mismatch');

    // Amount/unit/action substitution rejected.
    expect($stub->authorizeHolderOperation('ai', 'cred-school-a', $schoolA, $accountA, 'reserve', 9000, 'XCR')->allowed)->toBeFalse()
        ->and($stub->authorizeHolderOperation('ai', 'cred-school-a', $schoolA, $accountA, 'reserve', 1000, 'USD')->allowed)->toBeFalse()
        ->and($stub->authorizeHolderOperation('ai', 'cred-school-a', $schoolA, $accountA, 'capture', 1000, 'XCR')->allowed)->toBeFalse();

    // Valid holder admission succeeds and carries synthetic witness marker.
    $valid = $stub->authorizeHolderOperation('ai', 'cred-school-a', $schoolA, $accountA, 'reserve', 2500, 'XCR', 'ai.run_execution');
    expect($valid->allowed)->toBeTrue()
        ->and($valid->canonicalAccountId)->toBe($accountA)
        ->and($valid->metadata['witness'])->toBe(SyntheticCreditAccountAuthority::WITNESS_KIND);

    // Revoked principal denied for new reserve/read, but bounded obligation recovery remains permitted for retained hold.
    expect($stub->authorizeHolderOperation('ai', 'cred-revoked', $schoolA, $accountA, 'reserve', 1000, 'XCR')->allowed)->toBeFalse();
    $stub->registerRetainedObligation('res-01', 'ai', 'op-01', $accountA, 2500);
    expect($stub->authorizeBoundedRecovery('ai', 'op-01', 'res-01', $accountA, 'capture', 2000)->allowed)->toBeTrue()
        ->and($stub->authorizeBoundedRecovery('ai', 'op-01', 'res-01', $accountA, 'capture', 3000)->allowed)->toBeFalse()
        ->and($stub->authorizeBoundedRecovery('ai', 'op-01', 'res-01', $accountA, 'reserve', 1000)->allowed)->toBeFalse();

    // Ambiguous accounts refused until canonical account is designated.
    $ambiguous = $stub->resolveCanonicalAccount($schoolA, [$accountA, $accountB]);
    expect($ambiguous->allowed)->toBeFalse()
        ->and($ambiguous->reason)->toBe('commerce.account_ambiguous')
        ->and($ambiguous->billingStatus)->toBe('unreconciled');

    $stub->designateCanonicalAccount($schoolA, $accountA);
    $resolved = $stub->resolveCanonicalAccount($schoolA, [$accountA, $accountB]);
    expect($resolved->allowed)->toBeTrue()
        ->and($resolved->canonicalAccountId)->toBe($accountA);
});

it('requires verified authority to use a granted school portal', function (string $proof): void {
    $school = new Ref('edufy', 'school', '01920000-0000-7000-8000-0000000000a1');
    $catalog = new SchoolPortalCatalogConnection($school);
    if ($proof === 'invalid') {
        SchoolPortalAuthorityFixture::bind();
    } else {
        SchoolPortalAuthorityFixture::bind($school->externalId);
    }
    if ($proof === 'missing') {
        app()->instance(AuthorityVerifier::class, new UnavailableAuthorityVerifier);
    }
    if ($proof === 'no credential') {
        request()->headers->remove('X-Actor-Credential');
    }
    expect(config('tariffler.authority.require_proof_for_read'))->toBeTrue();

    DB::purge('commerce');
    DB::purge('commerce::direct');
    DB::extend('commerce', fn () => $catalog);
    DB::setDefaultConnection('commerce');

    if ($proof === 'valid') {
        expect(app(SchoolPortalEntitlementPort::class)->allowsSchoolPortal($school->externalId))->toBeTrue();

        return;
    }

    try {
        app(TenantRuntime::class)->run(
            Selection::tenant(new IsolationIdentity('school', $school->externalId), new ProfileRef('laravel-scoped', 1)),
            new Purpose('marketplace:school-portal'),
            fn () => app(SchoolPortalProvisioner::class)->provision($school->externalId, 'school-a', 'School A'),
        );
        $this->fail('Provisioning accepted a portal entitlement without verified authority.');
    } catch (HttpExceptionInterface $error) {
        expect($error->getStatusCode())->toBe(403)
            ->and($error->getMessage())->toBe('school_portal_entitlement_required');
    }
})->with(['valid', 'missing', 'invalid', 'no credential']);
