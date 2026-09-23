<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Erasure;

use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;

final readonly class JournalRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'DP-08 §2.3, инв. 56: нормативный учебный архив.');
    }
}
