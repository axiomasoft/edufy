<?php

declare(strict_types=1);

namespace Moderation\Application\Crisis;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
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
        });
    }
}
