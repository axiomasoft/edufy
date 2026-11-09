<?php

declare(strict_types=1);

namespace Government\Tests\Unit\Vetting;

use Government\Application\Vetting\ApplicantActorContext;
use Government\Application\Vetting\UnavailableDocumentaryApplicantAuthority;
use Government\Application\Vetting\UnavailableDocumentaryAttachmentStage;
use Government\Tests\Support\ControlledVettingClock;
use Government\Tests\Support\SyntheticDocumentaryVettingWitness;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class DocumentaryReviewerAdmissionTest extends TestCase
{
    public function test_default_unavailable_documentary_ports_fail_closed(): void
    {
        $clock = new ControlledVettingClock;
        $authority = new UnavailableDocumentaryApplicantAuthority;
        $stage = new UnavailableDocumentaryAttachmentStage;
        $initial = new ApplicantActorContext(
            userId: '01920000-0000-7000-8000-000000000401',
            sessionId: '01920000-0000-7000-8000-000000000402',
            credentialJti: '01920000-0000-7000-8000-000000000403',
            credentialExpiresAt: (int) floor($clock->wallSeconds()) + 300,
            observedAt: (int) floor($clock->wallSeconds()),
        );

        foreach ([
            fn () => $authority->authenticateApplicant('cred', '01920000-0000-7000-8000-000000000404', 'government.vetting.submit', $clock),
            fn () => $authority->revalidateApplicant('cred', $initial, '01920000-0000-7000-8000-000000000404', 'government.vetting.submit', $clock),
        ] as $call) {
            try {
                $call();
                self::fail('Default documentary applicant authority must fail closed (M1/M2/M3).');
            } catch (LogicException $e) {
                self::assertStringContainsString('M1/M2/M3', $e->getMessage());
            }
        }

        foreach ([
            fn () => $stage->status('prep', $initial->userId, $initial->sessionId, $initial->credentialJti, [], [], 0, $clock),
            fn () => $stage->prepare('prep', $initial->userId, $initial->sessionId, $initial->credentialJti, [], [], 0, $clock),
            fn () => $stage->commitBinding($initial->userId, $initial->sessionId, $initial->credentialJti, 'prep', 0, 'hash'),
        ] as $call) {
            try {
                $call();
                self::fail('Default documentary attachment stage must fail closed (M2/M3).');
            } catch (LogicException $e) {
                self::assertStringContainsString('M2/M3', $e->getMessage());
            }
        }
    }

    public function test_synthetic_documentary_witness_enforces_credential_expiry_revocation_and_prepare_conflicts(): void
    {
        $clock = new ControlledVettingClock;
        $witness = new SyntheticDocumentaryVettingWitness;
        $candidate = '01920000-0000-7000-8000-000000000411';
        $reviewer = '01920000-0000-7000-8000-000000000412';
        $ministry = '01920000-0000-7000-8000-000000000413';
        $verification = '01920000-0000-7000-8000-000000000414';
        $fileA = '01920000-0000-7000-8000-000000000415';
        $opId = '01920000-0000-7000-8000-000000000416';

        $candidateCred = $witness->issueCredential($candidate, $clock, isReviewerOnly: false);
        $reviewerCred = $witness->issueCredential($reviewer, $clock, isReviewerOnly: true);

        $actor = $witness->authenticateApplicant($candidateCred, $opId, 'government.vetting.submit', $clock);
        self::assertSame($candidate, $actor->userId);
        self::assertFalse($actor->isReviewerOnly);

        $reviewerActor = $witness->authenticateApplicant($reviewerCred, $opId, 'government.vetting.submit', $clock);
        self::assertTrue($reviewerActor->isReviewerOnly);

        $versionA = $witness->registerFile($fileA, $ministry, 'accepted');
        $status0 = $witness->status('prep-1', $candidate, $verification, $ministry, [], [$fileA], 0, $clock);
        self::assertSame('absent', $status0['status']);

        $prepared = $witness->prepare('prep-1', $candidate, $verification, $ministry, [], [$fileA], 0, $clock);
        self::assertSame([$versionA], $prepared->fileVersionIds);

        try {
            $witness->status('prep-1', $candidate, $verification, $ministry, [], [$fileA], 1, $clock);
            self::fail('Reusing prepare_key with changed revision must fail.');
        } catch (LogicException $e) {
            self::assertStringContainsString('staging_prepare_conflict', $e->getMessage());
        }

        $witness->revokeCredential($candidateCred);
        try {
            $witness->authenticateApplicant($candidateCred, $opId, 'government.vetting.submit', $clock);
            self::fail('Revoked credential must be rejected.');
        } catch (AuthorizationException $e) {
            self::assertStringContainsString('applicant_unauthenticated', $e->getMessage());
        }
    }

    public function test_applicant_actor_context_rejects_invalid_uuid_or_expired_window(): void
    {
        try {
            new ApplicantActorContext('not-a-uuid', '01920000-0000-7000-8000-000000000421', '01920000-0000-7000-8000-000000000422', 200, 100);
            self::fail('Invalid UUID must throw InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Invalid applicant principal', $e->getMessage());
        }

        try {
            new ApplicantActorContext('01920000-0000-7000-8000-000000000420', '01920000-0000-7000-8000-000000000421', '01920000-0000-7000-8000-000000000422', 100, 100);
            self::fail('Expired timestamp must throw InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Expired applicant principal', $e->getMessage());
        }
    }
}
