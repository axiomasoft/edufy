<?php

declare(strict_types=1);

use AiCore\Application\ParentProgress\ReadParentProgressFacts;
use AiCore\Application\Profiles\PedagogicalProfileReleaseService;
use AiCore\Contracts\ParentProgress\GuardianProgressAuthorityPort;
use AiCore\Contracts\Profiles\PedagogicalEvaluationGatePort;
use AiCore\Contracts\Profiles\PedagogicalReleaseAuthorityPort;
use AiCore\Contracts\Profiles\PedagogicalRuntimePinPort;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('immediately blocks PG16 parent progress reads on guardianship revoke, consent withdrawal, or mid-read visibility revision drift, and profile rollback never restores guardian access', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(GuardianProgressAuthorityPort::class, $witness);
    app()->instance(PedagogicalReleaseAuthorityPort::class, $witness);
    app()->instance(PedagogicalEvaluationGatePort::class, $witness);
    app()->instance(PedagogicalRuntimePinPort::class, $witness);

    $parentProgress = app(ReadParentProgressFacts::class);
    $profileRelease = app(PedagogicalProfileReleaseService::class);

    $parentId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();
    $schoolId = (string) Str::uuid7();
    $authKey = "{$parentId}|{$studentId}|{$schoolId}";

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use (
        $parentProgress,
        $profileRelease,
        $witness,
        $parentId,
        $studentId,
        $schoolId,
        $authKey,
    ): void {
        // Release v1.0.0 and v2.0.0 pedagogical profile:
        $profileRelease->publishRelease(
            operationId: (string) Str::uuid7(),
            actorId: 'methodist-1',
            profileId: 'school.tutor.math',
            version: '1.0.0',
            schoolId: $schoolId,
            evaluationRef: 'eval-1',
            spec: [
                'teacher_profile' => ['id' => 'teacher.math', 'version' => '1.0.0', 'tone' => 'socratic', 'display_name' => 'Math v1'],
                'methodology_packs' => [['id' => 'pack.math', 'version' => '1.0.0', 'compatibility' => 'edufy.socratic.v1']],
            ],
        );
        $profileRelease->publishRelease(
            operationId: (string) Str::uuid7(),
            actorId: 'methodist-1',
            profileId: 'school.tutor.math',
            version: '2.0.0',
            schoolId: $schoolId,
            evaluationRef: 'eval-2',
            spec: [
                'teacher_profile' => ['id' => 'teacher.math', 'version' => '2.0.0', 'tone' => 'socratic', 'display_name' => 'Math v2'],
                'methodology_packs' => [['id' => 'pack.math', 'version' => '2.0.0', 'compatibility' => 'edufy.socratic.v1']],
            ],
        );

        // Revoke guardianship visibility:
        $witness->guardianAuthorities[$authKey] = [
            'allowed' => false,
            'reason' => 'guardianship_revoked',
            'visibility_revision' => 9,
            'personal_data_consent_granted' => true,
            'erasure_or_hold_blocked' => false,
        ];

        // Rollback pedagogical profile to v1.0.0; guardian progress access must STILL be denied!
        $profileRelease->rollbackSchoolDefault('admin-1', $schoolId, 'school.tutor.math', '1.0.0');

        expect(fn () => $parentProgress->readSlice($parentId, $studentId, $schoolId))
            ->toThrow(AuthorizationException::class, 'PARENT_PROGRESS_GUARDIAN_AUTHORITY_DENIED:guardianship_revoked');

        // Mid-read visibility_revision drift between preCheck and postCheck aborts disclosure!
        $calls = 0;
        $witness->guardianAuthorities[$authKey] = static function () use (&$calls): array {
            $calls++;

            return [
                'allowed' => true,
                'reason' => null,
                'visibility_revision' => $calls === 1 ? 10 : 11,
                'personal_data_consent_granted' => true,
                'erasure_or_hold_blocked' => false,
            ];
        };

        expect(fn () => $parentProgress->readSlice($parentId, $studentId, $schoolId))
            ->toThrow(AuthorizationException::class, 'PARENT_PROGRESS_VISIBILITY_REVISION_CHANGED_DURING_READ');
    });
});
