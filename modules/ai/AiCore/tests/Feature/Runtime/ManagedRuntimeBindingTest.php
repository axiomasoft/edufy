<?php

declare(strict_types=1);

use AiCore\Application\Runtime\BindManagedRuntime;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP08RuntimeWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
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

it('fails closed in production container when ManagedRuntimePort is not bound to an external runtime', function (): void {
    $school = aiLifecycleSchool();
    $sessionId = (string) Str::uuid7();

    aiInSchool($school->id, function () use ($school, $sessionId): void {
        expect(fn () => app(BindManagedRuntime::class)->bind(
            schoolId: $school->id,
            sessionId: $sessionId,
            agentCode: 'tutor_chat_text',
            actorId: (string) Str::uuid7(),
            executorEpoch: 1,
            profileDigest: 'sha256:profile',
            consentRef: 'consent:1',
        ))->toThrow(CapabilityUnavailable::class);
    });
});

it('binds managed runtime in tenant scope, enforces monotonic epoch fencing, and inspects incoming pins', function (): void {
    $school = aiLifecycleSchool();
    $sessionId = (string) Str::uuid7();
    $actorId = (string) Str::uuid7();
    $witness = new SyntheticP08RuntimeWitnesses;
    app()->instance(ManagedRuntimePort::class, $witness);

    aiInSchool($school->id, function () use ($school, $sessionId, $actorId): void {
        $service = app(BindManagedRuntime::class);

        $receipt = $service->bind(
            schoolId: $school->id,
            sessionId: $sessionId,
            agentCode: 'tutor_chat_text',
            actorId: $actorId,
            executorEpoch: 1,
            profileDigest: 'sha256:profile-v1',
            consentRef: 'consent:grant-v1',
        );

        expect($receipt->status)->toBe('bound')
            ->and($receipt->schoolId)->toBe($school->id)
            ->and($receipt->executorEpoch)->toBe(1)
            ->and($receipt->laravelCompatible)->toBeTrue();

        expect(fn () => $service->advanceEpoch($school->id, $sessionId, 2, 1))->toThrow(DomainException::class, 'MANAGED_RUNTIME_EPOCH_MUST_INCREASE');

        $advanced = $service->advanceEpoch($school->id, $sessionId, 1, 2, 'worker_reclaim');
        expect($advanced->status)->toBe('fenced')
            ->and($advanced->executorEpoch)->toBe(2);

        $pin = $service->inspectIncomingPin('agentools', 'e8f6188', '0.2.0');
        expect($pin['changed'])->toBeTrue()
            ->and($pin['status'])->toBe('revalidated_changed_pin');
    });
});
