<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Erasure;

use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;

final readonly class BillingRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'DP-08 §2.3, инв. 2/53: неизменяемый финансовый учёт.');
    }
}
