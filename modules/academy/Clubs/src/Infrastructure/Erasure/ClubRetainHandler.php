<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Erasure;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

final readonly class ClubRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'DP-08 §2.3: история участия и посещаемости секций сохраняется как учебный факт.');
    }
}
