<?php

declare(strict_types=1);

use AiCore\Infrastructure\Unavailable\Domain\UnavailableManagedRuntime;
use AiCore\Tests\Support\SyntheticP08RuntimeWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on the default UnavailableManagedRuntime binding until external AgenTools runtime is connected', function (): void {
    $unavailable = new UnavailableManagedRuntime;

    foreach ([
        fn () => $unavailable->bindRuntime('school-1', 'sess-1', 'tutor_chat_text', 'actor-1', 1, 'digest-1', 'consent-1'),
        fn () => $unavailable->advanceEpoch('school-1', 'sess-1', 1, 2),
        fn () => $unavailable->assertEpochCurrent('school-1', 'sess-1', 1),
        fn () => $unavailable->recoverOutcome('school-1', 'inv-1', 'run-1', 1, 'hash-1'),
        fn () => $unavailable->verifyIncomingPackagePin('agentools', 'rev-a', 'rev-b'),
    ] as $call) {
        try {
            $call();
            $this->fail('Expected CapabilityUnavailable from UnavailableManagedRuntime.');
        } catch (CapabilityUnavailable $e) {
            expect($e->owner)->toBe('ai')
                ->and($e->reason)->toBeIn(['laravel13_managed_entry_not_configured', 'changed_compatible_incoming_capability_not_configured']);
        }
    }
});

it('binds Laravel 13 compatible managed runtime, fences stale executor epochs, and revalidates only changed incoming pins', function (): void {
    $witness = new SyntheticP08RuntimeWitnesses;
    $schoolId = '0195f3c0-0000-7000-8000-000000000101';
    $sessionId = '0195f3c0-0000-7000-8000-000000000202';

    $bound = $witness->bindRuntime($schoolId, $sessionId, 'tutor_chat_text', 'student-1', 1, 'profile-sha256', 'consent-v1');
    expect($bound->status)->toBe('bound')
        ->and($bound->laravelCompatible)->toBeTrue()
        ->and($bound->executorEpoch)->toBe(1)
        ->and($bound->metadata['witness'])->toBe(SyntheticP08RuntimeWitnesses::WITNESS_KIND)
        ->and($witness->assertEpochCurrent($schoolId, $sessionId, 1))->toBeTrue();

    $fenced = $witness->advanceEpoch($schoolId, $sessionId, 1, 2, 'worker_reclaim');
    expect($fenced->status)->toBe('fenced')
        ->and($fenced->executorEpoch)->toBe(2)
        ->and($witness->assertEpochCurrent($schoolId, $sessionId, 1))->toBeFalse()
        ->and($witness->assertEpochCurrent($schoolId, $sessionId, 2))->toBeTrue();

    $staleAttempt = $witness->advanceEpoch($schoolId, $sessionId, 1, 3, 'late_worker');
    expect($staleAttempt->status)->toBe('stale_epoch_rejected')
        ->and($staleAttempt->reason)->toBe('runtime.stale_epoch_fenced');

    $unchangedPin = $witness->verifyIncomingPackagePin('vaulter', 'eb22246', 'eb22246');
    $changedPin = $witness->verifyIncomingPackagePin('chatom', '0.1.0', '0.2.0');
    expect($unchangedPin['changed'])->toBeFalse()
        ->and($unchangedPin['static_intake_reused'])->toBeTrue()
        ->and($changedPin['changed'])->toBeTrue()
        ->and($changedPin['static_intake_reused'])->toBeFalse()
        ->and($changedPin['status'])->toBe('revalidated_changed_pin');
});
