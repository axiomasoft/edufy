<?php

declare(strict_types=1);

use Billing\Tests\Support\SyntheticPackageUsageWitness;

it('retains unknown package invocation holds without auto-releasing possible provider cost', function (): void {
    $witness = new SyntheticPackageUsageWitness;

    $decision = $witness->inspectUnknownInvocation('ai', 'res-unknown-1', 'inv-timeout-1', 'provider_outcome_unknown');

    expect($decision->allowed)->toBeTrue()
        ->and($decision->status)->toBe('retained_unknown')
        ->and($decision->reservationId)->toBe('res-unknown-1')
        ->and($decision->metadata['witness'])->toBe(SyntheticPackageUsageWitness::WITNESS_KIND)
        ->and($decision->metadata['auto_released'])->toBeFalse();
});
