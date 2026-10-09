<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Commerce\BillingMetrics;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: commerce capability is not available in the ai service until pending:C4.2; every call throws before any SQL/IO. */
final class CommerceBillingMetrics implements BillingMetrics
{
    public function recordBijectionRepair(): void
    {
        throw new CapabilityUnavailable('ai.commerce.billing_metrics.recordBijectionRepair', 'commerce', 'pending:C4.2');
    }
}
