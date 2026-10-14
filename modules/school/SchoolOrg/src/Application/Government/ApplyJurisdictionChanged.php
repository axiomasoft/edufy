<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Government;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Contracts\SchoolMinistryDenormWriter;

/**
 * C2.1: consumer of gov.school.jurisdiction_changed (payload validated by the event contract). Applies the revisioned
 * projection inside the school tenant; returns false for a duplicate or out-of-order delivery.
 */
final readonly class ApplyJurisdictionChanged
{
    public function __construct(private TenantContext $tenant, private SchoolMinistryDenormWriter $writer) {}

    /** @param array{school_id: string, ministry_id: string, revision: int} $payload */
    public function handle(array $payload): bool
    {
        return $this->tenant->runFor(new TenantKey('school', $payload['school_id']),
            fn (): bool => $this->writer->applyJurisdiction($payload['school_id'], $payload['ministry_id'], $payload['revision']));
    }
}
