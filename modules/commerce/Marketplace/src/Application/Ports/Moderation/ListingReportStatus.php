<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Moderation;

/** A2.4 consumer port (moderation capability, pending:C5.1): open/confirmed moderation reports for a listing (replaces foreign Moderation Report ORM queries) */
interface ListingReportStatus
{
    public function hasOpenReport(string $listingId): bool;

    public function hasConfirmedViolation(string $listingId): bool;
}
