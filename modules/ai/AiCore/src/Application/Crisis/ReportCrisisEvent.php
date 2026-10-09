<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;

final readonly class ReportCrisisEvent
{
    public function __construct(private CrisisReporter|false|null $reporter = null) {}

    public function execute(CrisisReportData $data): string
    {
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->reporter, \AiCore\Contracts\CrisisReporter::class)->report(data: $data);
    }
}
