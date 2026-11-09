<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Erasure;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

final readonly class SchoolOrgRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'DP-08, инв. 55: история состава учебных групп и назначения преподавателей сохраняется.');
    }
}
