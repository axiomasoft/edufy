<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Moderation;

/** Consumer port (moderation capability, wire client Infrastructure/Clients/Moderation): open/confirmed moderation reports for a listing (replaces foreign Moderation Report ORM queries) */
interface ListingReportStatus
{
    public function hasOpenReport(string $listingId): bool;

    public function hasConfirmedViolation(string $listingId): bool;
}
