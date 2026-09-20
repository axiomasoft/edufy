<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;

final readonly class ReportCrisisEvent
{
    public function __construct(private CrisisReporter $reporter) {}

    public function execute(CrisisReportData $data): string
    {
        return $this->reporter->report(data: $data);
    }
}
