<?php

declare(strict_types=1);

use Billing\Infrastructure\Unavailable\Domain\UnavailablePackageUsageSettlement;
use Billing\Tests\Support\SyntheticPackageUsageWitness;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on the default UnavailablePackageUsageSettlement binding', function (): void {
    $stub = new UnavailablePackageUsageSettlement;

    foreach ([
        fn () => $stub->admitPackageInvocation('ai', 'op-1', 'hash-1', 'acc-1', 100, 'ai.run', 300),
        fn () => $stub->settleKnownInvocation('ai', 'res-1', 'evt-1', 1, 'actual', 'complete', 1, 100),
        fn () => $stub->releaseProvenNotSentInvocation('ai', 'res-1', 'refused', 0, false, 'pre_dispatch_policy_denied'),
        fn () => $stub->inspectUnknownInvocation('ai', 'res-1', 'inv-1', 'provider_timeout'),
    ] as $call) {
        try {
            $call();
            $this->fail('Expected CapabilityUnavailable from UnavailablePackageUsageSettlement.');
        } catch (CapabilityUnavailable $e) {
            expect($e->owner)->toBe('commerce')
                ->and($e->reason)->toBe('production_usage_admission_protocol_not_configured');
        }
    }
});

it('enforces idempotent usage event capture, versioned replacement chain rules, and proven-not-sent release on the synthetic witness', function (): void {
    $witness = new SyntheticPackageUsageWitness;

    $admitted = $witness->admitPackageInvocation('ai', 'op-1', 'hash-1', 'acc-1', 2500, 'ai.run:tutor', 300);
    expect($admitted->allowed)->toBeTrue()
        ->and($admitted->status)->toBe('admitted')
        ->and($admitted->metadata['witness'])->toBe(SyntheticPackageUsageWitness::WITNESS_KIND);

    $firstCapture = $witness->settleKnownInvocation('ai', 'res-1', 'evt-1', 1, 'actual', 'complete', 1, 2000);
    $replayCapture = $witness->settleKnownInvocation('ai', 'res-1', 'evt-1', 1, 'actual', 'complete', 1, 2000);
    $conflictCapture = $witness->settleKnownInvocation('ai', 'res-1', 'evt-1', 1, 'actual', 'complete', 1, 2400);

    expect($firstCapture->allowed)->toBeTrue()
        ->and($firstCapture->replayed)->toBeFalse()
        ->and($replayCapture->allowed)->toBeTrue()
        ->and($replayCapture->replayed)->toBeTrue()
        ->and($conflictCapture->allowed)->toBeFalse()
        ->and($conflictCapture->status)->toBe('idempotency_conflict');

    // Replacement chain requires valid supersedesEventId.
    $badReplacement = $witness->settleKnownInvocation('ai', 'res-1', 'evt-2', 2, 'actual', 'complete', 1, 2100, 'evt-wrong');
    $validReplacement = $witness->settleKnownInvocation('ai', 'res-1', 'evt-2', 2, 'actual', 'complete', 1, 2100, 'evt-1');

    expect($badReplacement->allowed)->toBeFalse()
        ->and($badReplacement->status)->toBe('invalid_replacement_chain')
        ->and($validReplacement->allowed)->toBeTrue()
        ->and($validReplacement->metadata['supersedes_event_id'])->toBe('evt-1');

    $released = $witness->releaseProvenNotSentInvocation('ai', 'res-2', 'refused', 0, false, 'pre_dispatch_budget_refused');
    expect($released->allowed)->toBeTrue()
        ->and($released->status)->toBe('released');
});
