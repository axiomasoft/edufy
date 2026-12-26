<?php

declare(strict_types=1);

namespace Moderation\Application\Reports;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Moderation\Domain\Enums\ReportReason;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;

final readonly class HeldMessageReportWriter
{
    public function open(?string $schoolId, string $senderId): string
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.reports.heldmessagereportwriter.open', 'moderation');
        $report = Report::query()->create([
            'school_id' => $schoolId,
            'reporter_id' => $senderId,
            'reportable_type' => 'users',
            'reportable_id' => $senderId,
            'reason' => ReportReason::Inappropriate,
            'status' => ReportStatus::Open,
        ]);

        return $report->id;
    }
}
