<?php

declare(strict_types=1);

use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;

it('records per-invocation fallback usage without double-charging failed primary attempts and holds unknown certainty', function (): void {
    $witness = new SyntheticP09TextJourneyWitnesses;

    $actualFallback = $witness->recordFallbackAndUsage(
        schoolId: 'school-usage-1',
        sessionId: 'sess-u1',
        invocationId: 'inv-u1',
        primaryDeploymentId: 'dep-ru-primary',
        selectedDeploymentId: 'dep-ru-backup',
        fallbackReason: 'primary_transport_timeout_before_dispatch',
        promptTokens: 120,
        cachedPromptTokens: 40,
        completionTokens: 60,
        costMinorUnits: 35,
        certainty: 'actual',
    );

    expect($actualFallback->fallbackOccurred)->toBeTrue()
        ->and($actualFallback->settlementAction)->toBe('capture')
        ->and($actualFallback->costMinorUnits)->toBe(35)
        ->and($actualFallback->metadata['double_charge_prevented'])->toBeTrue();

    $unknown = $witness->recordFallbackAndUsage(
        schoolId: 'school-usage-1',
        sessionId: 'sess-u1',
        invocationId: 'inv-u2',
        primaryDeploymentId: 'dep-ru-primary',
        selectedDeploymentId: 'dep-ru-primary',
        fallbackReason: 'none',
        promptTokens: 100,
        cachedPromptTokens: 0,
        completionTokens: 0,
        costMinorUnits: 20,
        certainty: 'unknown',
    );

    expect($unknown->settlementAction)->toBe('hold_reconcile')
        ->and($unknown->certainty)->toBe('unknown');

    $notSent = $witness->recordFallbackAndUsage(
        schoolId: 'school-usage-1',
        sessionId: 'sess-u1',
        invocationId: 'inv-u3',
        primaryDeploymentId: 'dep-ru-primary',
        selectedDeploymentId: null,
        fallbackReason: 'all_candidates_rejected',
        promptTokens: 100,
        cachedPromptTokens: 20,
        completionTokens: 0,
        costMinorUnits: 25,
        certainty: 'failed_before_dispatch',
    );

    expect($notSent->settlementAction)->toBe('release')
        ->and($notSent->costMinorUnits)->toBe(0);
});
