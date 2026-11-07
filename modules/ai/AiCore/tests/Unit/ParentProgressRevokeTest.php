<?php

declare(strict_types=1);

use AiCore\Application\ParentProgress\ReadParentProgressFacts;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Auth\Access\AuthorizationException;

it('immediately blocks parent progress disclosure when guardianship is revoked, personal_data consent is withdrawn, or erasure/hold is active', function (): void {
    $tenant = app(TenantContext::class);
    $witness = new SyntheticP04DomainWitnesses;
    $reader = new ReadParentProgressFacts($tenant, $witness);

    $schoolId = '0195f000-0000-7000-8000-000000000010';
    $guardianId = '0195f000-0000-7000-8000-000000000002';
    $childId = '0195f000-0000-7000-8000-000000000001';
    $key = "{$guardianId}|{$childId}|{$schoolId}";

    $tenant->runFor(new TenantKey('school', $schoolId), function () use ($reader, $witness, $key, $guardianId, $childId, $schoolId): void {
        // 1. Personal data consent withdrawn -> denied before SQL read.
        $witness->guardianAuthorities[$key] = [
            'allowed' => true,
            'reason' => null,
            'visibility_revision' => 2,
            'personal_data_consent_granted' => false,
            'erasure_or_hold_blocked' => false,
        ];
        expect(fn () => $reader->readSlice($guardianId, $childId, $schoolId))
            ->toThrow(AuthorizationException::class, 'PARENT_PROGRESS_PERSONAL_DATA_CONSENT_REQUIRED');

        // 2. Active erasure or hold -> denied before SQL read.
        $witness->guardianAuthorities[$key] = [
            'allowed' => true,
            'reason' => null,
            'visibility_revision' => 3,
            'personal_data_consent_granted' => true,
            'erasure_or_hold_blocked' => true,
        ];
        expect(fn () => $reader->readSlice($guardianId, $childId, $schoolId))
            ->toThrow(AuthorizationException::class, 'PARENT_PROGRESS_BLOCKED_BY_ERASURE_OR_HOLD');

        // 3. Guardianship revoked -> denied before SQL read.
        $witness->guardianAuthorities[$key] = [
            'allowed' => false,
            'reason' => 'guardianship_revoked',
            'visibility_revision' => 4,
            'personal_data_consent_granted' => true,
            'erasure_or_hold_blocked' => false,
        ];
        expect(fn () => $reader->readSlice($guardianId, $childId, $schoolId))
            ->toThrow(AuthorizationException::class, 'PARENT_PROGRESS_GUARDIAN_AUTHORITY_DENIED:guardianship_revoked');
    });
});
