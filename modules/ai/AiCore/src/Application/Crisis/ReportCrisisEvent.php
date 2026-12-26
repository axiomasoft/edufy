<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ReportCrisisEvent
{
    public function __construct(private CrisisReporter|false|null $reporter = null) {}

    public function execute(CrisisReportData $data): string
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->reporter, CrisisReporter::class)->report(data: $data);
    }
}
