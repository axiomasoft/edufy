<?php

declare(strict_types=1);

namespace Moderation\Application\Reports;

use Moderation\Domain\Enums\ReportReason;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;
use Moderation\Infrastructure\Composition\OwnerAdmission;

final readonly class HeldMessageReportWriter
{
    public function open(?string $schoolId, string $senderId): string
    {
        OwnerAdmission::require('moderation.application.reports.heldmessagereportwriter.open');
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
