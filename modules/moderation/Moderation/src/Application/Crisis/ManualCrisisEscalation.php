<?php

declare(strict_types=1);

namespace Moderation\Application\Crisis;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use LogicException;
use Moderation\Application\Ports\Ai\CrisisReportData;
use Moderation\Application\Ports\Ai\CrisisReporter;
use Moderation\Application\Ports\Ai\CrisisSourceType;
use Moderation\Domain\Enums\ReportReason;
use Moderation\Domain\Models\Report;
use Moderation\Infrastructure\Composition\OwnerAdmission;

final readonly class ManualCrisisEscalation
{
    public function __construct(
        private CrisisReporter|false|null $reporter = null,
        private CrisisSourceResolver|false|null $sources = null,
        private TenantContext|false|null $tenant = null,
        private AuditPort|false|null $audit = null,
    ) {}

    public function fromDangerReport(Report $report, ?string $studentId, ?string $transcript = null): void
    {
        OwnerAdmission::require('moderation.application.crisis.manualcrisisescalation.fromDangerReport');
        if ($report->reason !== ReportReason::Danger) {
            return;
        }

        try {
            $this->report(
                report: $report,
                studentId: $studentId,
                transcript: $transcript,
                triggerSource: 'manual_report_danger',
                sourceType: CrisisSourceType::ModReport,
            );
        } catch (LogicException) {
            // Danger report without a resolvable student waits for moderator crisis decision.
        }
    }

    public function fromModeratorCrisisDecision(Report $report, ?string $studentId, ?string $transcript, string $actorId): void
    {
        OwnerAdmission::require('moderation.application.crisis.manualcrisisescalation.fromModeratorCrisisDecision');
        $this->report(
            report: $report,
            studentId: $studentId,
            transcript: $transcript,
            triggerSource: 'manual_moderator_crisis',
            sourceType: CrisisSourceType::ModReport,
        );
    }

    private function report(
        Report $report,
        ?string $studentId,
        ?string $transcript,
        string $triggerSource,
        CrisisSourceType $sourceType,
    ): void {
        OwnerAdmission::require('moderation.application.crisis.manualcrisisescalation.report');
        $schoolId = $report->school_id;
        if (! is_string($schoolId) || $schoolId === '') {
            throw new LogicException('Crisis escalation requires a school-bound report.');
        }

        $resolvedStudentId = $studentId ?? (is_string($report->reportable_id) ? $report->reportable_id : null);
        if (! is_string($resolvedStudentId) || $resolvedStudentId === '') {
            throw new LogicException('Crisis escalation requires a student subject.');
        }

        OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($report, $resolvedStudentId, $schoolId, $transcript, $triggerSource, $sourceType): void {
            try {
                $this->reportToAi($report, $resolvedStudentId, $schoolId, $transcript, $triggerSource, $sourceType);
            } catch (CapabilityUnavailable) {
                // C5.1: the AI crisis reporter is optional. The mandatory path stays human: the report remains in the
                // moderation FSM queue, its complaint event routes the required audience through Notifications, and
                // the missed AI hand-off is audited for the moderator.
                OwnerAdmission::resolve($this->audit, AuditPort::class)->write(new AuditRecord(
                    action: 'moderation.crisis.manual_without_ai',
                    schoolId: $schoolId,
                    objectType: 'mod_reports',
                    objectId: (string) $report->id,
                    payload: ['trigger_source' => $triggerSource],
                ));
            }
        });
    }

    private function reportToAi(
        Report $report,
        string $resolvedStudentId,
        string $schoolId,
        ?string $transcript,
        string $triggerSource,
        CrisisSourceType $sourceType,
    ): void {
        OwnerAdmission::resolve($this->reporter, CrisisReporter::class)->report(data: new CrisisReportData(
            studentId: $resolvedStudentId,
            schoolId: $schoolId,
            triggerSource: $triggerSource,
            category: 'manual_escalation',
            actionTaken: 'notify_staff',
            transcriptFragment: $transcript ?? $report->comment,
            confidence: null,
            sourceType: $sourceType->value,
            sourceId: (string) $report->id,
            sourceRef: is_string($report->reportable_ref) && $report->reportable_ref !== ''
                ? $report->reportable_ref
                : OwnerAdmission::resolve($this->sources, CrisisSourceResolver::class)->resolveRef(request: ['content_ref' => (string) $report->id]),
        ));
    }
}
