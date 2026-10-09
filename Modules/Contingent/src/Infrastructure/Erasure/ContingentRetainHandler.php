<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Erasure;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

final readonly class ContingentRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'DP-08 §2.3: история зачислений и доказательства консента сохраняются как прошлые факты.');
    }
}
