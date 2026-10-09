<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/CrisisReporter (owner: ai); disposition pending:C4.2 (A2.4). */
interface CrisisReporter
{
    public function report(CrisisReportData $data): string;
}
