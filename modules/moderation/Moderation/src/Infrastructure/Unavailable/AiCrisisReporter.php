<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Ai\CrisisReportData;
use Moderation\Application\Ports\Ai\CrisisReporter;

/** A2.4: ai capability is not available in the moderation service until pending:C4.2; every call throws before any SQL/IO. */
final class AiCrisisReporter implements CrisisReporter
{
    public function report(CrisisReportData $data): string
    {
        throw new CapabilityUnavailable('moderation.ai.crisis_reporter.report', 'ai', 'pending:moderation.ai.crisis_reporter.report');
    }
}
