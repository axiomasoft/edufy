<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Erasure;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

final readonly class BillingRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(
            action: 'retain',
            retentionBasis: 'Структурный retain контура bil_. Норма и срок P0.13/OQ-22 не названы; финансовые строки не удаляются.',
        );
    }
}
