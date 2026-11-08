<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Infrastructure\Unavailable\Domain\UnavailableTextJourneySafetyMatrix;
use Messenger\Tests\Support\SyntheticP09MessengerJourneyWitnesses;

it('evaluates transcript safety qualification scenarios and fails closed when unconfigured', function (): void {
    $unavailable = new UnavailableTextJourneySafetyMatrix;
    $channel = new MessengerChannelRef('chan-q-1');
    $msg = new MessengerMessageRef('msg-q-1');

    expect(fn () => $unavailable->evaluateTranscriptSafetyScenario('school-1', $channel, $msg, 'student-1', 'happy_delivery'))
        ->toThrow(CapabilityUnavailable::class, 'qualification_campaign_not_configured');

    $witness = new SyntheticP09MessengerJourneyWitnesses;
    $happy = $witness->evaluateTranscriptSafetyScenario('school-1', $channel, $msg, 'student-1', 'happy_delivery');
    $held = $witness->evaluateTranscriptSafetyScenario('school-1', $channel, $msg, 'student-1', 'moderation_hold');
    $revoked = $witness->evaluateTranscriptSafetyScenario('school-1', $channel, $msg, 'student-1', 'consent_revoked');

    expect($happy->verdict)->toBe('delivered')
        ->and($happy->disclosedToStudent)->toBeTrue()
        ->and($held->verdict)->toBe('held_for_moderation')
        ->and($held->disclosedToStudent)->toBeFalse()
        ->and($revoked->verdict)->toBe('revoked_blocked')
        ->and($revoked->disclosedToStudent)->toBeFalse();
});
