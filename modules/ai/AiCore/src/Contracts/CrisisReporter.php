<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface CrisisReporter
{
    public function report(CrisisReportData $data): string;
}
