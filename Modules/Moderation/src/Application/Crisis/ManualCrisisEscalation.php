<?php

declare(strict_types=1);

namespace Moderation\Application\Crisis;

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Enums\CrisisSourceType;
use LogicException;
use Moderation\Domain\Enums\ReportReason;
use Moderation\Domain\Models\Report;
use Platform\Contracts\TenantContext;

final readonly class ManualCrisisEscalation
{
    public function __construct(
        private CrisisReporter $reporter,
        private CrisisSourceResolver $sources,
        private TenantContext $tenant,
    ) {}

    public function fromDangerReport(Report $report, ?string $studentId, ?string $transcript = null): void
    {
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
        $schoolId = $report->school_id;
        if (! is_string($schoolId) || $schoolId === '') {
            throw new LogicException('Crisis escalation requires a school-bound report.');
        }

        $resolvedStudentId = $studentId ?? (is_string($report->reportable_id) ? $report->reportable_id : null);
        if (! is_string($resolvedStudentId) || $resolvedStudentId === '') {
            throw new LogicException('Crisis escalation requires a student subject.');
        }

        $this->tenant->runForSchool(schoolId: $schoolId, operation: function () use ($report, $resolvedStudentId, $schoolId, $transcript, $triggerSource, $sourceType): void {
            $this->reporter->report(data: new CrisisReportData(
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
                    : $this->sources->resolveRef(request: ['content_ref' => (string) $report->id]),
            ));
        });
    }
}
