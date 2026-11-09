<?php

declare(strict_types=1);

use Journal\Application\Ports\Identity\CanonicalAccountResolver;
use Journal\Infrastructure\Clients\Identity\HttpCanonicalAccountResolver;

// Account history is identity-owned: the school service reads it over identity.principal.resolve, never locally.
it('reads account history from the identity owner', function (): void {
    expect(app(CanonicalAccountResolver::class))->toBeInstanceOf(HttpCanonicalAccountResolver::class);
});
