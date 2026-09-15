<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Vetting;

use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;

final readonly class ClubVerificationRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'D246 / DP-08 §2.3: история допуска руководителя сохраняется; автоматическое каскадное удаление запрещено.');
    }
}
