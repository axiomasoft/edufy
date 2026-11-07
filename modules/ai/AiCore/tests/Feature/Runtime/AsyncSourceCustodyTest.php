<?php

declare(strict_types=1);

use AiCore\Application\ChatTranscript\VerifyAsyncSourceCustody;
use AiCore\Contracts\ChatTranscript\AsyncSourceCustodyPort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP08RuntimeWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('enforces tenant-scoped committed source lineage before encryption and closes dereference on source invalidation', function (): void {
    $school = aiLifecycleSchool();
    $otherSchool = aiLifecycleSchool();
    $sessionId = (string) Str::uuid7();
    $payloadId = (string) Str::uuid7();
    $witness = new SyntheticP08RuntimeWitnesses;
    app()->instance(AsyncSourceCustodyPort::class, $witness);

    aiInSchool($school->id, function () use ($school, $otherSchool, $sessionId, $payloadId): void {
        $custody = app(VerifyAsyncSourceCustody::class);

        // Cross-tenant call is rejected by TenantKey::assertColumn.
        expect(fn () => $custody->registerBeforeEncryption(
            schoolId: $otherSchool->id,
            sessionId: $sessionId,
            payloadId: $payloadId,
            sourceRef: 'knowkit:passage:42',
            sourceRevision: 1,
            purpose: 'tutor_turn',
            classification: 'confidential',
        ))->toThrow(LogicException::class);

        $lineage = $custody->registerBeforeEncryption(
            schoolId: $school->id,
            sessionId: $sessionId,
            payloadId: $payloadId,
            sourceRef: 'knowkit:passage:42',
            sourceRevision: 2,
            purpose: 'tutor_turn',
            classification: 'confidential',
        );
        expect($lineage->allowed)->toBeTrue()
            ->and($lineage->watermark)->toBe(2);

        $deref = $custody->dereference($school->id, $sessionId, $payloadId, 'student-1', 'read_turn');
        expect($deref->allowed)->toBeTrue()
            ->and($deref->closed)->toBeFalse();

        $invalidated = $custody->invalidate($school->id, $sessionId, 'knowkit:passage:42', 2, 'consent_revoked');
        expect($invalidated->closed)->toBeTrue()
            ->and($invalidated->redacted)->toBeTrue();

        $afterRevoke = $custody->dereference($school->id, $sessionId, $payloadId, 'student-1', 'read_turn');
        expect($afterRevoke->allowed)->toBeFalse()
            ->and($afterRevoke->closed)->toBeTrue()
            ->and($afterRevoke->redacted)->toBeTrue();
    });
});
