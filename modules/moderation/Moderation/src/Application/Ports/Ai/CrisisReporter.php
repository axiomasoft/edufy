<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/CrisisReporter (owner: ai); owner integration pending. */
interface CrisisReporter
{
    public function report(CrisisReportData $data): string;
}
