<?php

declare(strict_types=1);

namespace Moderation\Contracts;

use Platform\Contracts\RetentionHoldLookupFailed;

interface ActiveComplaintReader
{
    /** @throws RetentionHoldLookupFailed */
    public function isActive(string $reportId): bool;
}
