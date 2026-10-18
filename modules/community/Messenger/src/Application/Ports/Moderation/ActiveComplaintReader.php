<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Moderation;

use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;

/** Local consumer copy of Moderation/Contracts/ActiveComplaintReader (owner: moderation); API via Infrastructure/Clients/Moderation. */
interface ActiveComplaintReader
{
    /** @throws RetentionHoldLookupFailed */
    public function isActive(string $reportId): bool;
}
