<?php

declare(strict_types=1);

use AiCore\Tests\Support\SyntheticP08RuntimeWitnesses;

it('fences stale executor epochs and prevents blind provider replay on uncertain or in-flight outcomes', function (): void {
    $witness = new SyntheticP08RuntimeWitnesses;
    $schoolId = '0195f3c0-0000-7000-8000-000000000101';

    $unknown = $witness->recoverOutcome($schoolId, 'inv-unknown', 'run-1', 2, 'hash-abc');
    expect($unknown->stage)->toBe('in_flight')
        ->and($unknown->certainty)->toBe('unknown')
        ->and($unknown->action)->toBe('retain_pending_reconcile')
        ->and($unknown->reservationAction)->toBe('retain')
        ->and($unknown->metadata['provider_replay'])->toBeFalse();

    $witness->configureOutcome(
        invocationId: 'inv-complete',
        stage: 'complete',
        certainty: 'actual',
        requestHash: 'hash-abc',
        responseText: 'Verified tutor answer',
        reservationAction: 'capture',
        fencedEpoch: 3,
    );

    // Stale worker epoch 2 is fenced and cannot finalize or overwrite epoch 3.
    $stale = $witness->recoverOutcome($schoolId, 'inv-complete', 'run-1', 2, 'hash-abc');
    expect($stale->stage)->toBe('fenced')
        ->and($stale->action)->toBe('reject_stale_worker')
        ->and($stale->reservationAction)->toBe('retain');

    // Hash mismatch is refused.
    $mismatch = $witness->recoverOutcome($schoolId, 'inv-complete', 'run-1', 3, 'hash-wrong');
    expect($mismatch->stage)->toBe('conflict')
        ->and($mismatch->action)->toBe('reject_hash_mismatch');

    // Current epoch 3 with matching request hash recovers the deterministic outcome without re-dispatching.
    $recovered = $witness->recoverOutcome($schoolId, 'inv-complete', 'run-1', 3, 'hash-abc');
    expect($recovered->stage)->toBe('complete')
        ->and($recovered->certainty)->toBe('actual')
        ->and($recovered->action)->toBe('finalize_captured')
        ->and($recovered->reservationAction)->toBe('capture')
        ->and($recovered->responseText)->toBe('Verified tutor answer')
        ->and($recovered->metadata['provider_replay'])->toBeFalse();
});
