<?php

declare(strict_types=1);

namespace Moderation\Domain\Fsm\Guards;

use Contingent\Domain\Models\SchoolStaff;
use Illuminate\Support\Carbon;
use Moderation\Domain\Enums\ReportResolution;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Models\ModelSnapshot;

final readonly class SanctionsGuard
{
    public function __construct(private SettingsPort $settings) {}

    /** @param array<string, mixed> $payload */
    public function reportTargetIsTeacher(array $payload): bool
    {
        if (($payload['reportable_type'] ?? null) !== 'users') {
            return false;
        }
        $targetId = $payload['reportable_id'] ?? null;

        return is_string($targetId)
            && SchoolStaff::query()->where('user_id', $targetId)->exists();
    }

    /** @param array<string, mixed> $payload */
    public function linkedReportHasSanctionResolution(array $payload): bool
    {
        $reportId = $payload['report_id'] ?? null;
        if (! is_string($reportId)) {
            return false;
        }

        return Report::query()->whereKey($reportId)->where('resolution', ReportResolution::Sanction)->exists();
    }

    /** @param array<string, mixed> $subject */
    public function canExpire(array $subject): bool
    {
        $kind = $subject['kind'] ?? null;
        $endsAt = $subject['ends_at'] ?? null;
        if ($kind !== SanctionKind::TeachingSuspension->value || $endsAt === null) {
            return false;
        }
        if (! $endsAt instanceof \DateTimeInterface && ! is_string($endsAt)) {
            return false;
        }
        $deadline = $endsAt instanceof \DateTimeInterface ? $endsAt : Carbon::parse($endsAt);

        return now('UTC')->greaterThanOrEqualTo($deadline);
    }

    /** @param array<string, mixed> $payload */
    public function canSubmitAppeal(array $payload): bool
    {
        $sanctionId = $payload['sanction_id'] ?? null;
        if (! is_string($sanctionId)) {
            return false;
        }
        $sanction = Sanction::query()->find($sanctionId);
        if ($sanction === null || ! in_array($sanction->status, [SanctionStatus::Active, SanctionStatus::Expired], true)) {
            return false;
        }
        if (Appeal::query()->where('sanction_id', $sanctionId)->exists()) {
            return false;
        }
        $windowDays = ModelSnapshot::intFromScalar($this->settings->resolve(key: 'mod.teacher_appeal_window_days'));
        $deadline = $sanction->starts_at->addDays($windowDays);

        return now('UTC')->lessThanOrEqualTo($deadline);
    }
}
