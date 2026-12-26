<?php

declare(strict_types=1);

namespace Moderation\Domain\Fsm\Guards;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Carbon;
use Moderation\Application\Ports\Platform\SettingsPort;
use Moderation\Application\Ports\School\SchoolStaffDirectory;
use Moderation\Contracts\SchoolSanctionAdmissionPort;
use Moderation\Domain\Enums\ReportResolution;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;

final readonly class SanctionsGuard
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    /** @param array<string, mixed> $payload */
    public function reportTargetIsTeacher(array $payload): bool
    {
        RuntimeOwnerAdmission::requireFor('moderation.domain.fsm.guards.sanctionsguard.reportTargetIsTeacher', 'moderation');
        if (($payload['reportable_type'] ?? null) !== 'users') {
            return false;
        }
        $targetId = $payload['reportable_id'] ?? null;

        $prepared = app(SchoolSanctionAdmissionPort::class)->reportTarget($payload);
        if ($prepared !== null) {
            return $prepared;
        }

        return is_string($targetId)
            && app(SchoolStaffDirectory::class)->isStaff(userId: $targetId);
    }

    /** @param array<string, mixed> $payload */
    public function linkedReportHasSanctionResolution(array $payload): bool
    {
        $reportId = $payload['report_id'] ?? null;
        if (! is_string($reportId)) {
            return false;
        }

        RuntimeOwnerAdmission::requireFor('moderation.domain.fsm.guards.sanctionsguard.linkedReportHasSanctionResolution', 'moderation');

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
        RuntimeOwnerAdmission::requireFor('moderation.domain.fsm.guards.sanctionsguard.canSubmitAppeal', 'moderation');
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
        $windowDays = ModelSnapshot::intFromScalar(RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'mod.teacher_appeal_window_days'));
        $deadline = $sanction->starts_at->addDays($windowDays);

        return now('UTC')->lessThanOrEqualTo($deadline);
    }
}
