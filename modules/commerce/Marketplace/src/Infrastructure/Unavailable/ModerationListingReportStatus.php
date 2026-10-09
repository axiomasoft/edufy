<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Moderation\ListingReportStatus;

/** A2.4: moderation capability is not available in the commerce service until pending:C5.1; every call throws before any SQL/IO. */
final class ModerationListingReportStatus implements ListingReportStatus
{
    public function hasOpenReport(string $listingId): bool
    {
        throw new CapabilityUnavailable('commerce.moderation.listing_report_status.hasOpenReport', 'moderation', 'pending:C5.1');
    }

    public function hasConfirmedViolation(string $listingId): bool
    {
        throw new CapabilityUnavailable('commerce.moderation.listing_report_status.hasConfirmedViolation', 'moderation', 'pending:C5.1');
    }
}
