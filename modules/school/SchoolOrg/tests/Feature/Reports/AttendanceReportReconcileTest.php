<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Reports;

use Carbon\CarbonImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\Test;
use SchoolOrg\Application\Reports\AttendanceReportGovernanceService;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\ReportAuthorityPort;
use SchoolOrg\Contracts\ReportPolicyPort;
use SchoolOrg\Tests\Support\SyntheticReportGovernanceWitness;

final class AttendanceReportReconcileTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string SCHOOL_A = '01960000-0000-7000-8000-000000000601';

    private const string CLASS_A = '01960000-0000-7000-8000-000000000602';

    private const string YEAR_A = '01960000-0000-7000-8000-000000000603';

    private const string TERM_A = '01960000-0000-7000-8000-000000000604';

    private const string AUTHOR_A = '01960000-0000-7000-8000-000000000605';

    private const string REVIEWER_B = '01960000-0000-7000-8000-000000000606';

    private const string DIRECTOR_C = '01960000-0000-7000-8000-000000000607';

    private const string UNAUTHORIZED_D = '01960000-0000-7000-8000-000000000608';

    private const string STUDENT_1 = '01960000-0000-7000-8000-000000000609';

    #[Test]
    public function status_cancel_and_reconcile_handle_pre_commit_cancel_and_post_commit_recovery(): void
    {
        $witness = new SyntheticReportGovernanceWitness;
        $witness->grantActor(self::AUTHOR_A, self::SCHOOL_A, ['create', 'author_confirm', 'read']);
        $witness->grantActor(self::REVIEWER_B, self::SCHOOL_A, ['review', 'read']);
        $witness->grantActor(self::DIRECTOR_C, self::SCHOOL_A, ['school_approve', 'status', 'cancel', 'reconcile', 'read']);
        $this->app->instance(ReportAuthorityPort::class, $witness);
        $this->app->instance(ReportPolicyPort::class, $witness);

        $service = $this->app->make(AttendanceReportGovernanceService::class);
        $now = CarbonImmutable::parse('2026-11-07T12:00:00Z');

        $v1 = $service->saveDraftVersion(
            callerService: 'school',
            operationId: 'op-rec-v1',
            actorId: self::AUTHOR_A,
            schoolId: self::SCHOOL_A,
            classId: self::CLASS_A,
            academicYearId: self::YEAR_A,
            termId: self::TERM_A,
            expectedRevision: null,
            documentPayload: [
                'source_binding_sha256' => str_repeat('a', 64),
                'completeness' => 'complete',
                'validity' => 'current',
                'term_ended' => true,
            ],
            policyInputs: [
                'processing_basis_ref' => 'basis:1',
                'retention_policy_revision' => 1,
                'subject_map_revision' => 1,
                'hold_policy_ref' => 'hold:1',
                'preview_policy_revision' => 1,
            ],
            subjectUserIds: [self::STUDENT_1],
        );

        // Unauthorized status check is never turned into 'absent'
        try {
            $service->status('school', 'op-unknown', self::UNAUTHORIZED_D, self::SCHOOL_A, $v1->document_id);
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('principal_or_school_scope_denied', $e->reason);
        }

        // Authorized status check for unknown operation returns 'absent'
        $absent = $service->status('school', 'op-unknown', self::DIRECTOR_C, self::SCHOOL_A, $v1->document_id);
        self::assertSame('absent', $absent['status']);

        // Cancel before commit records 'cancelled' (no_effect) and blocks late approval with same operation_id
        $service->confirmByAuthor(self::AUTHOR_A, self::SCHOOL_A, $v1->document_id, 1, $v1->content_sha256);
        $service->decideReview(self::REVIEWER_B, self::SCHOOL_A, $v1->document_id, 1, $v1->content_sha256, $v1->source_binding_sha256, 'accepted');
        $prevCancel = $service->issueConfirmablePreview(self::DIRECTOR_C, self::SCHOOL_A, $v1->document_id, 1, 'op-cancelled-before-commit', $now);

        $cancelled = $service->cancel('school', 'op-cancelled-before-commit', self::DIRECTOR_C, self::SCHOOL_A, $v1->document_id, 'User aborted');
        self::assertSame('cancelled', $cancelled['status']);

        try {
            $service->approveSchoolDocumentVersion(
                callerService: 'school',
                operationId: 'op-cancelled-before-commit',
                approverActorId: self::DIRECTOR_C,
                schoolId: self::SCHOOL_A,
                documentId: $v1->document_id,
                expectedRevision: 1,
                previewId: $prevCancel->previewId,
                expectedBindingSha256: $prevCancel->bindingSha256,
                expectedContentSha256: $v1->content_sha256,
                expectedSourceBindingSha256: $v1->source_binding_sha256,
                now: $now->addSeconds(10),
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('operation_already_cancelled', $e->reason);
        }

        // Fresh preview & commit succeeds; late cancel after commit cannot undo committed approval
        $prevCommit = $service->issueConfirmablePreview(self::DIRECTOR_C, self::SCHOOL_A, $v1->document_id, 1, 'op-committed', $now);
        $service->approveSchoolDocumentVersion(
            callerService: 'school',
            operationId: 'op-committed',
            approverActorId: self::DIRECTOR_C,
            schoolId: self::SCHOOL_A,
            documentId: $v1->document_id,
            expectedRevision: 1,
            previewId: $prevCommit->previewId,
            expectedBindingSha256: $prevCommit->bindingSha256,
            expectedContentSha256: $v1->content_sha256,
            expectedSourceBindingSha256: $v1->source_binding_sha256,
            now: $now->addSeconds(15),
        );

        $lateCancel = $service->cancel('school', 'op-committed', self::DIRECTOR_C, self::SCHOOL_A, $v1->document_id, 'Too late');
        self::assertSame('applied', $lateCancel['status']);
        self::assertTrue($lateCancel['cancel_ignored']);

        $reconciled = $service->reconcileOperation('school', 'op-committed', self::DIRECTOR_C, self::SCHOOL_A, $v1->document_id);
        self::assertSame('applied', $reconciled['status']);
        self::assertTrue($reconciled['reconciled']);
    }
}
