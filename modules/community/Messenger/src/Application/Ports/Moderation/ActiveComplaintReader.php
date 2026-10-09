<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Moderation;

use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;

/** Local consumer copy of Moderation/Contracts/ActiveComplaintReader (owner: moderation); disposition pending:C5.1 (A2.5). */
interface ActiveComplaintReader
{
    /** @throws RetentionHoldLookupFailed */
    public function isActive(string $reportId): bool;
}
