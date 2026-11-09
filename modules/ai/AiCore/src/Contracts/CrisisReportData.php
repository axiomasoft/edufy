<?php

declare(strict_types=1);

namespace AiCore\Contracts;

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
