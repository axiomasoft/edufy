<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Application\Ports\Ai\CrisisDetectionResult;

/** A2.4: ai capability is not available in the moderation service until pending:C4.2; every call throws before any SQL/IO. */
final class AiCrisisDetectionParser implements CrisisDetectionParser
{
    public function parse(array $output): CrisisDetectionResult
    {
        throw new CapabilityUnavailable('moderation.ai.crisis_detection_parser.parse', 'ai', 'pending:moderation.ai.crisis_detection_parser.parse');
    }
}
