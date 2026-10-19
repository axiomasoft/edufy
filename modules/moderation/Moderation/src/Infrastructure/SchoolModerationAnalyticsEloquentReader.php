<?php

declare(strict_types=1);

namespace Moderation\Infrastructure;

use Moderation\Contracts\SchoolModerationAnalyticsReader;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;
use Moderation\Infrastructure\Composition\OwnerAdmission;

final readonly class SchoolModerationAnalyticsEloquentReader implements SchoolModerationAnalyticsReader
{
    public function openReportCount(string $schoolId): int
    {
        OwnerAdmission::require('moderation.infrastructure.schoolmoderationanalyticseloquentreader.openReportCount');

        return Report::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereIn(column: 'status', values: [ReportStatus::Open->value, ReportStatus::InReview->value])
            ->count();
    }
}
