<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Application\Ports\Ai\CrisisDetectionResult;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class AiCrisisDetectionParser implements CrisisDetectionParser
{
    public function parse(array $output): CrisisDetectionResult
    {
        throw new CapabilityUnavailable('moderation.ai.crisis_detection_parser.parse', 'ai', 'pending:moderation.ai.crisis_detection_parser.parse');
    }
}
