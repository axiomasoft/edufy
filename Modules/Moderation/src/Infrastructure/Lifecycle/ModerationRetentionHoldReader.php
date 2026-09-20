<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Lifecycle;

use Moderation\Contracts\ActiveComplaintReader;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Platform\Contracts\RetentionHoldLookupFailed;
use Platform\Contracts\RetentionHoldReader;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;
use Throwable;

final readonly class ModerationRetentionHoldReader implements ActiveComplaintReader, RetentionHoldReader
{
    public function skipReason(string $table, string $rowId): ?string
    {
        try {
            if ($this->hasActiveSanctionForRow(table: $table, rowId: $rowId)) {
                return 'active_sanction';
            }
        } catch (RetentionHoldLookupFailed $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RetentionHoldLookupFailed(message: $exception->getMessage(), previous: $exception);
        }

        return null;
    }

    public function isActive(string $reportId): bool
    {
        try {
            return Report::withoutGlobalScope(BelongsToSchoolScope::class)
                ->whereKey($reportId)
                ->whereIn('status', [ReportStatus::Open->value, ReportStatus::InReview->value])
                ->exists();
        } catch (Throwable $exception) {
            throw new RetentionHoldLookupFailed(message: $exception->getMessage(), previous: $exception);
        }
    }

    private function hasActiveSanctionForRow(string $table, string $rowId): bool
    {
        if (Sanction::withoutGlobalScope(BelongsToSchoolScope::class)
            ->where('status', SanctionStatus::Active->value)
            ->where('scope_type', $table)
            ->where('scope_id', $rowId)
            ->exists()) {
            return true;
        }

        $reportIds = Report::withoutGlobalScope(BelongsToSchoolScope::class)
            ->where('reportable_type', $table)
            ->where('reportable_id', $rowId)
            ->pluck('id');

        if ($reportIds->isEmpty()) {
            return false;
        }

        return Sanction::withoutGlobalScope(BelongsToSchoolScope::class)
            ->where('status', SanctionStatus::Active->value)
            ->whereIn('report_id', $reportIds)
            ->exists();
    }
}
