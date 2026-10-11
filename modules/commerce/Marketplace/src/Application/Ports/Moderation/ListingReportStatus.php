<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Moderation;

/** A2.4 consumer port (moderation capability, api since C5.1: wire client Infrastructure/Clients/Moderation): open/confirmed moderation reports for a listing (replaces foreign Moderation Report ORM queries) */
interface ListingReportStatus
{
    public function hasOpenReport(string $listingId): bool;

    public function hasConfirmedViolation(string $listingId): bool;
}
