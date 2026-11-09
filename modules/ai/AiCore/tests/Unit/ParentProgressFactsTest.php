<?php

declare(strict_types=1);

use AiCore\Application\ParentProgress\ReadParentProgressFacts;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableGuardianProgressAuthority;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Auth\Access\AuthorizationException;

it('fails closed on default UnavailableGuardianProgressAuthority adapter', function (): void {
    expect(fn () => (new UnavailableGuardianProgressAuthority)->authorizeGuardianProgressRead('g1', 'c1', 's1'))
        ->toThrow(CapabilityUnavailable::class);
});

it('rejects ParentLink.consent_given, staff roles, and whole-transcript requests before any database access', function (): void {
    $tenant = app(TenantContext::class);
    $witness = new SyntheticP04DomainWitnesses;
    $reader = new ReadParentProgressFacts($tenant, $witness);

    $schoolId = '0195f000-0000-7000-8000-000000000010';
    $guardianId = '0195f000-0000-7000-8000-000000000002';
    $childId = '0195f000-0000-7000-8000-000000000001';

    $tenant->runFor(new TenantKey('school', $schoolId), function () use ($reader, $guardianId, $childId, $schoolId): void {
        expect(fn () => $reader->readSlice($guardianId, $childId, $schoolId, [
            'rely_on_parent_link_consent_given' => true,
        ]))->toThrow(AuthorizationException::class, 'PARENT_LINK_CONSENT_GIVEN_IS_NOT_PERSONAL_DATA_OR_GUARDIAN_AUTHORITY');

        expect(fn () => $reader->readSlice($guardianId, $childId, $schoolId, [
            'actor_role' => 'homeroom_teacher',
        ]))->toThrow(AuthorizationException::class, 'STAFF_ROLE_CANNOT_USE_PARENT_PROGRESS_PROTOCOL');

        expect(fn () => $reader->readSlice($guardianId, $childId, $schoolId, [
            'include_raw_transcript' => true,
        ]))->toThrow(AuthorizationException::class, 'PARENT_PROGRESS_FORBIDS_WHOLE_TRANSCRIPT_DISCLOSURE');
    });
});
