<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableParentProgressVisibility;

it('fails closed in UnavailableParentProgressVisibility with school.parent_progress.visibility_authority_unavailable', function (): void {
    $adapter = new UnavailableParentProgressVisibility;

    try {
        $adapter->authorizeParentProgressScope('p1', 's1', 'sch-1');
        $this->fail('Expected CapabilityUnavailable.');
    } catch (CapabilityUnavailable $e) {
        expect($e->getMessage())->toContain('school.parent_progress.visibility');
    }
});
