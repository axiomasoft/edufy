<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/CrisisReportData (owner: ai); disposition pending:C4.2 (A2.4). */
final readonly class CrisisReportData
{
    public function __construct(
        public string $studentId,
        public string $schoolId,
        public string $triggerSource,
        public string $category,
        public string $actionTaken,
        public ?string $transcriptFragment = null,
        public ?float $confidence = null,
        public ?string $sourceType = null,
        public ?string $sourceId = null,
        public ?string $sourceRef = null,
        public ?string $aiTaskId = null,
        public ?string $aiSessionId = null,
    ) {}
}
