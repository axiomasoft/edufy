<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Erasure;

use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;

final readonly class ContingentRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'DP-08 §2.3: история зачислений и доказательства консента сохраняются как прошлые факты.');
    }
}
