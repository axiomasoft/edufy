<?php

declare(strict_types=1);

use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;

it('fences stale worker epochs and holds unknown usage without blind provider replay', function (): void {
    $witness = new SyntheticP09TextJourneyWitnesses;
    $witness->fenceSessionEpoch('school-rec-1', 'sess-rec-1', 4);

    $stale = $witness->recoverInterruptedTurn(
        schoolId: 'school-rec-1',
        sessionId: 'sess-rec-1',
        executionId: 'exec-1',
        invocationId: 'inv-1',
        executorEpoch: 2,
        requestHash: 'hash-1',
    );

    expect($stale->outcome)->toBe('restarted_epoch_fenced')
        ->and($stale->replayPermitted)->toBeFalse()
        ->and($stale->fencedEpoch)->toBe(4);

    $unknown = $witness->recoverInterruptedTurn(
        schoolId: 'school-rec-1',
        sessionId: 'sess-rec-1',
        executionId: 'exec-1',
        invocationId: 'inv-1',
        executorEpoch: 4,
        requestHash: 'hash-1',
        consentStatus: 'active',
        usageCertainty: 'unknown',
    );

    expect($unknown->outcome)->toBe('unknown_usage_held')
        ->and($unknown->reservationAction)->toBe('hold_reconcile')
        ->and($unknown->replayPermitted)->toBeFalse();
});
