<?php

declare(strict_types=1);

namespace Government\Infrastructure\Vetting;

use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;

final readonly class MinistryVerificationRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'FSM-23 / INV-137: preserve the historical documentary basis of government access.');
    }
}
