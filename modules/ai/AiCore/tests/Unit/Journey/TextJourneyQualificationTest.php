<?php

declare(strict_types=1);

use AiCore\Infrastructure\Unavailable\Domain\UnavailableTextJourneyRecovery;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('evaluates happy, revoke, restart, and unknown-usage qualification matrix and fails closed when unconfigured', function (): void {
    $unavailable = new UnavailableTextJourneyRecovery;

    expect(fn () => $unavailable->qualifySafetyAndRecoveryMatrix('school-qual-1', 'sess-q1', 'student-q1', 'happy_turn_completion'))
        ->toThrow(CapabilityUnavailable::class, 'qualification_campaign_and_live_test_inputs_not_configured');

    $witness = new SyntheticP09TextJourneyWitnesses;

    $happy = $witness->qualifySafetyAndRecoveryMatrix('school-qual-1', 'sess-q1', 'student-q1', 'happy_turn_completion', ['epoch' => 1]);
    $revoked = $witness->qualifySafetyAndRecoveryMatrix('school-qual-1', 'sess-q1', 'student-q1', 'consent_revoked_mid_turn', ['epoch' => 2]);
    $restart = $witness->qualifySafetyAndRecoveryMatrix('school-qual-1', 'sess-q1', 'student-q1', 'worker_restart_epoch_fence', ['epoch' => 2]);
    $unknown = $witness->qualifySafetyAndRecoveryMatrix('school-qual-1', 'sess-q1', 'student-q1', 'unknown_usage_timeout', ['epoch' => 2]);

    expect($happy->outcome)->toBe('recovered_complete')
        ->and($happy->reservationAction)->toBe('capture')
        ->and($revoked->outcome)->toBe('revoked_terminated')
        ->and($revoked->reservationAction)->toBe('release')
        ->and($restart->outcome)->toBe('restarted_epoch_fenced')
        ->and($restart->fencedEpoch)->toBe(3)
        ->and($unknown->outcome)->toBe('unknown_usage_held')
        ->and($unknown->reservationAction)->toBe('hold_reconcile')
        ->and($unknown->metadata['zero_cost_fabricated'])->toBeFalse();
});
