<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Contingent\Contracts\PlatformBanStaffMembership;
use Contingent\Domain\Models\SchoolStaff;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Crisis\ManualCrisisEscalation;
use Moderation\Domain\Enums\AppealStatus;
use Moderation\Domain\Enums\ReportResolution;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Events\ModerationAppealResolved;
use Moderation\Domain\Events\ModerationComplaintReported;
use Moderation\Domain\Events\ModerationSanctionIssued;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class SanctionsProcessHandler
{
    public function __construct(
        private StateMachinePort $machines,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private ManualCrisisEscalation $crisisEscalation,
        private PlatformBanStaffMembership $platformBanStaffMembership,
    ) {}

    /** @param array<string, mixed> $payload */
    public function reportAction(array $payload, ?string $actorId): string
    {
        $report = Report::query()->create([
            'school_id' => $payload['school_id'] ?? null,
            'reporter_id' => $actorId,
            'reportable_type' => $payload['reportable_type'] ?? 'users',
            'reportable_id' => $payload['reportable_id'] ?? null,
            'reportable_ref' => $payload['reportable_ref'] ?? null,
            'reason' => $payload['reason'] ?? 'other',
            'comment' => $payload['comment'] ?? null,
            'status' => ReportStatus::Open,
        ]);
        $this->events->publish(new ModerationComplaintReported(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: ['report_id' => $report->id, 'school_id' => $report->school_id, 'reportable_id' => $report->reportable_id],
            actor: ['type' => $actorId === null ? 'system' : 'user', 'id' => $actorId],
        ));
        $this->crisisEscalation->fromDangerReport(
            report: $report,
            studentId: is_string($payload['student_id'] ?? null) ? $payload['student_id'] : (is_string($payload['reportable_id'] ?? null) ? $payload['reportable_id'] : null),
            transcript: is_string($payload['transcript'] ?? null) ? $payload['transcript'] : (is_string($payload['comment'] ?? null) ? $payload['comment'] : null),
        );

        return $report->id;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function dismissAction(array $subject, array $payload): void
    {
        Report::query()->whereKey($subject['id'])->update([
            'resolved_at' => now('UTC'),
            'resolved_by' => $payload['_actor_id'] ?? null,
            'resolution' => ReportResolution::None,
        ]);
        $this->maybeEscalateCrisis(subject: $subject, payload: $payload);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function resolveNoSanctionAction(array $subject, array $payload): void
    {
        Report::query()->whereKey($subject['id'])->update([
            'resolved_at' => now('UTC'),
            'resolved_by' => $payload['_actor_id'] ?? null,
            'resolution' => ReportResolution::None,
        ]);
        $this->maybeEscalateCrisis(subject: $subject, payload: $payload);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function resolveWithSanctionAction(array $subject, array $payload): string
    {
        Report::query()->whereKey($subject['id'])->update([
            'resolved_at' => now('UTC'),
            'resolved_by' => $payload['_actor_id'] ?? null,
            'resolution' => ReportResolution::Sanction,
        ]);

        $sanctionId = $this->machines->create(
            edge: 'sanctions.issue',
            subjectType: 'mod_sanction',
            payload: [
                'report_id' => $this->stringField(data: $subject, key: 'id'),
                'school_id' => $this->optionalString(data: $subject, key: 'school_id') ?? $this->optionalString(data: $payload, key: 'school_id'),
                'user_id' => $this->optionalString(data: $payload, key: 'user_id') ?? $this->optionalString(data: $subject, key: 'reportable_id'),
                'kind' => $payload['kind'] ?? SanctionKind::Warning->value,
                'reason' => is_string($payload['reason'] ?? null) ? $payload['reason'] : 'Sanction issued from complaint resolution.',
                'issued_by' => $this->optionalActorId(payload: $payload),
                'starts_at' => is_string($payload['starts_at'] ?? null) ? $payload['starts_at'] : now('UTC')->toIso8601String(),
                'ends_at' => $payload['ends_at'] ?? null,
            ],
            actorId: $this->optionalActorId(payload: $payload),
        );
        $this->maybeEscalateCrisis(subject: $subject, payload: $payload);

        return $sanctionId;
    }

    /** @param array<string, mixed> $payload */
    public function issueAction(array $payload, ?string $actorId): string
    {
        $kindValue = $payload['kind'] ?? SanctionKind::Warning->value;
        if (! is_string($kindValue) && ! is_int($kindValue)) {
            $kindValue = SanctionKind::Warning->value;
        }
        $kind = SanctionKind::from($kindValue);
        $userId = $this->stringField(data: $payload, key: 'user_id');
        $issue = fn (): string => DB::transaction(function () use ($payload, $actorId, $kind, $userId): string {
            $schoolId = $kind === SanctionKind::PlatformBan ? null : $this->optionalString(data: $payload, key: 'school_id');
            $sanction = Sanction::query()->create([
                'school_id' => $schoolId,
                'user_id' => $userId,
                'kind' => $kind,
                'issued_by' => $payload['issued_by'] ?? $actorId,
                'report_id' => $payload['report_id'] ?? null,
                'reason' => $payload['reason'] ?? 'Sanction issued.',
                'status' => SanctionStatus::Active,
                'starts_at' => $payload['starts_at'] ?? now('UTC'),
                'ends_at' => $payload['ends_at'] ?? null,
            ]);

            if ($kind === SanctionKind::TeachingSuspension && is_string($schoolId)) {
                SchoolStaff::query()
                    ->where('user_id', $userId)
                    ->where('school_id', $schoolId)
                    ->where('is_active', true)
                    ->update(['is_active' => false, 'fired_at' => now()]);
            }

            if ($kind === SanctionKind::PlatformBan) {
                $this->platformBanStaffMembership->deactivateAllForUser(userId: $userId);
            }

            $this->events->publish(new ModerationSanctionIssued(
                tenant: $this->tenant,
                registry: $this->registry,
                payload: array_filter([
                    'sanction_id' => $sanction->id,
                    'user_id' => $sanction->user_id,
                    'school_id' => $sanction->school_id,
                    'kind' => $sanction->kind->value,
                ], fn (mixed $value): bool => $value !== null),
                actor: ['type' => $actorId === null ? 'system' : 'user', 'id' => $actorId],
            ));

            return $sanction->id;
        });

        return $kind === SanctionKind::PlatformBan
            ? $this->tenant->runPlatform(operation: $issue)
            : $issue();
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function expireAction(array $subject, array $payload): void
    {
        $this->restoreMembershipIfAllowed(sanction: $this->requireSanction(subject: $subject));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function revokeAction(array $subject, array $payload): void
    {
        $sanctionId = $this->stringField(data: $subject, key: 'id');
        Sanction::query()->whereKey($sanctionId)->update(['revoked_at' => now('UTC')]);
        $this->restoreMembershipIfAllowed(sanction: $this->requireSanction(subject: $subject));
    }

    /** @param array<string, mixed> $payload */
    public function appealSubmit(array $payload, ?string $actorId): string
    {
        return Appeal::query()->create([
            'sanction_id' => $payload['sanction_id'],
            'submitted_by' => $actorId,
            'status' => AppealStatus::Submitted,
        ])->id;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function appealResolveAction(array $subject, array $payload, AppealStatus $status): void
    {
        Appeal::query()->whereKey($subject['id'])->update([
            'reviewed_by' => $payload['_actor_id'] ?? null,
            'resolution_notes' => $payload['resolution_notes'] ?? null,
            'resolved_at' => now('UTC'),
        ]);
        $this->events->publish(new ModerationAppealResolved(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: ['appeal_id' => $subject['id'], 'sanction_id' => $subject['sanction_id'], 'status' => $status->value],
            actor: ['type' => ($payload['_actor_id'] ?? null) === null ? 'system' : 'user', 'id' => $payload['_actor_id'] ?? null],
        ));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function appealOverturnAction(array $subject, array $payload): void
    {
        $this->appealResolveAction(subject: $subject, payload: $payload, status: AppealStatus::Overturned);
        $this->machines->fire(
            edge: 'sanctions.revoke',
            subjectType: 'mod_sanction',
            subjectId: $this->stringField(data: $subject, key: 'sanction_id'),
            actorId: $this->optionalActorId(payload: $payload),
            payload: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function maybeEscalateCrisis(array $subject, array $payload): void
    {
        $resolution = $payload['resolution'] ?? null;
        $isCrisis = ($payload['crisis'] ?? false) === true
            || $resolution === ReportResolution::Escalated->value
            || $resolution === ReportResolution::Escalated;

        if (! $isCrisis) {
            return;
        }

        $report = $this->requireReport(subject: $subject);
        $actorId = is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : 'system';
        $this->crisisEscalation->fromModeratorCrisisDecision(
            report: $report,
            studentId: is_string($payload['student_id'] ?? null) ? $payload['student_id'] : (is_string($subject['reportable_id'] ?? null) ? $subject['reportable_id'] : null),
            transcript: is_string($payload['transcript'] ?? null) ? $payload['transcript'] : null,
            actorId: $actorId,
        );
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    private function requireSanction(array $subject): Sanction
    {
        return Sanction::query()->whereKey($this->stringField(data: $subject, key: 'id'))->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    private function requireReport(array $subject): Report
    {
        return Report::query()->whereKey($this->stringField(data: $subject, key: 'id'))->firstOrFail();
    }

    /** @param array<string, mixed> $data */
    private function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new \LogicException("Sanctions field [{$key}] must be a non-empty string.");
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @param array<string, mixed> $payload */
    private function optionalActorId(array $payload): ?string
    {
        $value = $payload['_actor_id'] ?? null;

        return is_string($value) ? $value : null;
    }

    private function restoreMembershipIfAllowed(Sanction $sanction): void
    {
        if ($sanction->kind === SanctionKind::PlatformBan) {
            if (! Sanction::query()
                ->where('user_id', $sanction->user_id)
                ->where('status', SanctionStatus::Active)
                ->where('kind', SanctionKind::PlatformBan)
                ->whereKeyNot($sanction->id)
                ->exists()) {
                SchoolStaff::query()->where('user_id', $sanction->user_id)->update(['is_active' => true, 'fired_at' => null]);
            }

            return;
        }

        if ($sanction->kind !== SanctionKind::TeachingSuspension || $sanction->school_id === null) {
            return;
        }

        $hasBlocker = Sanction::query()
            ->where('user_id', $sanction->user_id)
            ->where('status', SanctionStatus::Active)
            ->whereKeyNot($sanction->id)
            ->where('kind', SanctionKind::PlatformBan)
            ->exists()
            || Sanction::query()
                ->where('user_id', $sanction->user_id)
                ->where('status', SanctionStatus::Active)
                ->whereKeyNot($sanction->id)
                ->where('kind', SanctionKind::TeachingSuspension)
                ->where('school_id', $sanction->school_id)
                ->exists();

        if (! $hasBlocker) {
            SchoolStaff::query()
                ->where('user_id', $sanction->user_id)
                ->where('school_id', $sanction->school_id)
                ->update(['is_active' => true, 'fired_at' => null]);
        }
    }
}
