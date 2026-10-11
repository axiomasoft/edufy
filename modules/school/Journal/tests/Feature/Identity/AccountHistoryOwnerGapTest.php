<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Identity\CanonicalAccountResolver;
use Journal\Infrastructure\Unavailable\IdentityCanonicalAccountResolver;

// C1.1: blocked case with a concrete missing owner. Until identity serves
// identity.canonical_account_resolver.{effective_id,history_ids}, the school service fails closed instead of
// guessing an account history locally.
it('fails closed on account history while the identity owner has no handler', function (): void {
    $resolver = app(CanonicalAccountResolver::class);

    expect($resolver)->toBeInstanceOf(IdentityCanonicalAccountResolver::class)
        ->and(fn () => $resolver->historyIds('01920000-0000-7000-8000-000000000001'))
        ->toThrow(CapabilityUnavailable::class, 'school.identity.canonical_account_resolver.historyIds')
        ->and(fn () => $resolver->effectiveId('01920000-0000-7000-8000-000000000001'))
        ->toThrow(CapabilityUnavailable::class, 'school.identity.canonical_account_resolver.effectiveId');
});
