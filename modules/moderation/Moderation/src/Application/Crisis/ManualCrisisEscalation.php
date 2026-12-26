<?php

declare(strict_types=1);

namespace Moderation\Application\Crisis;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;
use Moderation\Application\Ports\Ai\CrisisReportData;
use Moderation\Application\Ports\Ai\CrisisReporter;
use Moderation\Application\Ports\Ai\CrisisSourceType;
use Moderation\Domain\Enums\ReportReason;
use Moderation\Domain\Models\Report;
use Throwable;

final readonly class ManualCrisisEscalation
{
    public function __construct(
        private CrisisReporter|false|null $reporter = null,
        private CrisisSourceResolver|false|null $sources = null,
        private TenantContext|false|null $tenant = null,
        private AuditPort|false|null $audit = null,
    ) {}

    public function fromDangerReport(Report $report, ?string $studentId, ?string $transcript = null, ?bool $preparedAiFailed = null): void
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.crisis.manualcrisisescalation.fromDangerReport', 'moderation');
        if ($report->reason !== ReportReason::Danger) {
            return;
        }
        if ($report->school_id === null) {
            // Existing platform reports stay in their human queue; a school staff audience is not inferred.
            return;
        }
        if ($preparedAiFailed !== null) {
            app(RecordManualCrisisSignal::class)->execute($report, 'manual_report_danger');
            if ($preparedAiFailed) {
                $this->withoutAi($report, 'manual_report_danger');
            }

            return;
        }

        $this->report(
            report: $report,
            studentId: $studentId,
            transcript: $transcript,
            triggerSource: 'manual_report_danger',
            sourceType: CrisisSourceType::ModReport,
        );
    }

    /** Existing optional handoff, outside local locks; no report/notification/audit mutation here. */
    public function prepareDangerReport(Report $report): bool
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Optional report AI requires no caller transaction.');
        }
        try {
            $this->reportToAi($report, (string) $report->reportable_id, (string) $report->school_id,
                $report->comment, 'manual_report_danger', CrisisSourceType::ModReport);

            return false;
        } catch (Throwable) {
            return true;
        }
    }

    private function withoutAi(Report $report, string $triggerSource): void
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(new AuditRecord(
            action: 'moderation.crisis.manual_without_ai', schoolId: $report->school_id,
            objectType: 'mod_reports', objectId: (string) $report->id,
            payload: ['trigger_source' => $triggerSource],
        ));
    }

    public function fromModeratorCrisisDecision(Report $report, ?string $studentId, ?string $transcript, string $actorId): void
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.crisis.manualcrisisescalation.fromModeratorCrisisDecision', 'moderation');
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
        RuntimeOwnerAdmission::requireFor('moderation.application.crisis.manualcrisisescalation.report', 'moderation');
        $schoolId = $report->school_id;
        if (! is_string($schoolId) || $schoolId === '') {
            throw new LogicException('Crisis escalation requires a school-bound report.');
        }

        app(RecordManualCrisisSignal::class)->execute($report, $triggerSource);

        RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($report, $studentId, $schoolId, $transcript, $triggerSource, $sourceType): void {
            try {
                $resolvedStudentId = $studentId ?? (is_string($report->reportable_id) ? $report->reportable_id : null);
                if (! is_string($resolvedStudentId) || $resolvedStudentId === '') {
                    throw new LogicException('Optional AI hand-off requires a student subject.');
                }
                $this->reportToAi($report, $resolvedStudentId, $schoolId, $transcript, $triggerSource, $sourceType);
            } catch (Throwable) {
                // The committed human signal is independent of an absent subject, refused principal or unknown AI.
                $this->withoutAi($report, $triggerSource);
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
        RuntimeOwnerAdmission::resolveCollaborator($this->reporter, CrisisReporter::class)->report(data: new CrisisReportData(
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
                : RuntimeOwnerAdmission::resolveCollaborator($this->sources, CrisisSourceResolver::class)->resolveRef(request: ['content_ref' => (string) $report->id]),
        ));
    }
}
