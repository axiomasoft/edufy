<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Lifecycle;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Contracts\ActiveComplaintReader;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Enums\SanctionStatus;
use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;
use Edufy\Kernel\Lifecycle\RetentionHoldReader;
use Throwable;

final readonly class ModerationRetentionHoldReader implements ActiveComplaintReader, RetentionHoldReader
{
    public function skipReason(string $table, string $rowId): ?string
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.infrastructure.lifecycle.moderationretentionholdreader.skipReason');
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
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.infrastructure.lifecycle.moderationretentionholdreader.isActive');
        try {
            return DB::table('mod_reports')
                ->where('id', $reportId)
                ->whereIn('status', [ReportStatus::Open->value, ReportStatus::InReview->value])
                ->exists();
        } catch (Throwable $exception) {
            throw new RetentionHoldLookupFailed(message: $exception->getMessage(), previous: $exception);
        }
    }

    private function hasActiveSanctionForRow(string $table, string $rowId): bool
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.infrastructure.lifecycle.moderationretentionholdreader.hasActiveSanctionForRow');
        if (Str::isUuid($rowId) && DB::table('mod_sanctions')
            ->where('status', SanctionStatus::Active->value)
            ->where('scope_type', $table)
            ->where('scope_id', $rowId)
            ->exists()) {
            return true;
        }

        $reportIds = DB::table('mod_reports')
            ->where('reportable_type', $table)
            ->where(Str::isUuid($rowId) ? 'reportable_id' : 'reportable_ref', $rowId)
            ->pluck('id');

        if ($reportIds->isEmpty()) {
            return false;
        }

        return DB::table('mod_sanctions')
            ->where('status', SanctionStatus::Active->value)
            ->whereIn('report_id', $reportIds)
            ->exists();
    }
}
