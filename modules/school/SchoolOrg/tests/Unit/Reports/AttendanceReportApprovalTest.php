<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Application\Reports\AttendanceReportApprovalPreview;
use SchoolOrg\Application\Reports\AttendanceReportPreview;

final class AttendanceReportApprovalTest extends TestCase
{
    #[Test]
    public function unqualified_diagnostic_preview_is_never_confirmable_while_approval_preview_binds_hashes(): void
    {
        $diag = new AttendanceReportPreview(['document_id' => 'doc-1'], ['school_report_admission_unavailable']);
        self::assertFalse($diag->confirmable);
        self::assertContains('school_report_admission_unavailable', $diag->blockers);

        $approvalPreview = new AttendanceReportApprovalPreview(
            previewId: 'prev-1',
            operationId: 'op-1',
            actorId: 'director-1',
            schoolId: 'school-1',
            documentId: 'doc-1',
            revision: 1,
            effect: 'approve_school_document_version',
            contentSha256: str_repeat('a', 64),
            sourceBindingSha256: str_repeat('b', 64),
            bindingSha256: str_repeat('c', 64),
            issuedAt: '2026-11-07T10:00:00Z',
            expiresAt: '2026-11-07T10:05:00Z',
            confirmable: true,
            blockers: [],
        );
        self::assertTrue($approvalPreview->confirmable);
        self::assertSame('approve_school_document_version', $approvalPreview->effect);
    }
}
