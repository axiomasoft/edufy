<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Ai\CrisisReportData;
use Moderation\Application\Ports\Ai\CrisisReporter;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class AiCrisisReporter implements CrisisReporter
{
    public function report(CrisisReportData $data): string
    {
        throw new CapabilityUnavailable('moderation.ai.crisis_reporter.report', 'ai', 'pending:moderation.ai.crisis_reporter.report');
    }
}
