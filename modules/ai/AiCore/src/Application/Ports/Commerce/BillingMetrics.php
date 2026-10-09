<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** A2.4 consumer port (commerce capability, pending:C4.2): billing bijection-repair metric (replaces direct use of Billing Infrastructure/Metrics/BillingMetrics) */
interface BillingMetrics
{
    public function recordBijectionRepair(): void;
}
