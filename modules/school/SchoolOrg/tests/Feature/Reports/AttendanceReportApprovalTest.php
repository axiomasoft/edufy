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

final class AttendanceReportApprovalTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string SCHOOL_A = '01960000-0000-7000-8000-000000000501';

    private const string CLASS_A = '01960000-0000-7000-8000-000000000502';

    private const string YEAR_A = '01960000-0000-7000-8000-000000000503';

    private const string TERM_A = '01960000-0000-7000-8000-000000000504';

    private const string AUTHOR_A = '01960000-0000-7000-8000-000000000505';

    private const string EDITOR_B = '01960000-0000-7000-8000-000000000506';

    private const string REVIEWER_C = '01960000-0000-7000-8000-000000000507';

    private const string DIRECTOR_D = '01960000-0000-7000-8000-000000000508';

    private const string MERGED_DIRECTOR = '01960000-0000-7000-8000-000000000509';

    private const string STUDENT_1 = '01960000-0000-7000-8000-000000000510';

    /**
     * @return array<string, mixed>
     */
    private function validPolicies(): array
    {
        return [
            'processing_basis_ref' => 'basis:1',
            'retention_policy_revision' => 1,
            'subject_map_revision' => 1,
            'hold_policy_ref' => 'hold:1',
            'preview_policy_revision' => 1,
        ];
    }

    #[Test]
    public function enforces_confirmable_preview_invariants_separation_of_duties_and_exact_local_approval(): void
    {
        $witness = new SyntheticReportGovernanceWitness;
        $witness->grantActor(self::AUTHOR_A, self::SCHOOL_A, ['create', 'author_confirm', 'review', 'school_approve', 'read']);
        $witness->grantActor(self::EDITOR_B, self::SCHOOL_A, ['edit', 'school_approve', 'read']);
        $witness->grantActor(self::REVIEWER_C, self::SCHOOL_A, ['review', 'read']);
        $witness->grantActor(self::DIRECTOR_D, self::SCHOOL_A, ['school_approve', 'read']);
        // Merged director account whose historical alias was EDITOR_B
        $witness->grantActor(self::MERGED_DIRECTOR, self::SCHOOL_A, ['school_approve', 'read'], ['director'], self::MERGED_DIRECTOR, [self::EDITOR_B]);
        $this->app->instance(ReportAuthorityPort::class, $witness);
        $this->app->instance(ReportPolicyPort::class, $witness);

        $service = $this->app->make(AttendanceReportGovernanceService::class);
        $now = CarbonImmutable::parse('2026-11-07T12:00:00Z');

        // Draft with open correction request and unreviewed AI inference is nonconfirmable
        $v1 = $service->saveDraftVersion(
            callerService: 'school',
            operationId: 'op-app-v1',
            actorId: self::AUTHOR_A,
            schoolId: self::SCHOOL_A,
            classId: self::CLASS_A,
            academicYearId: self::YEAR_A,
            termId: self::TERM_A,
            expectedRevision: null,
            documentPayload: [
                'source_binding_sha256' => str_repeat('1', 64),
                'completeness' => 'complete',
                'validity' => 'current',
                'term_ended' => false,
                'unmarked_opportunities' => 2,
                'author_assertions' => [['kind' => 'correction_request', 'status' => 'open']],
                'ai_inferences' => [['summary' => 'trend', 'reviewed_by_human' => false]],
            ],
            policyInputs: $this->validPolicies(),
            subjectUserIds: [self::STUDENT_1],
        );

        $blockedPreview = $service->issueConfirmablePreview(self::DIRECTOR_D, self::SCHOOL_A, $v1->document_id, 1, 'op-prev-1', $now);
        self::assertFalse($blockedPreview->confirmable);
        self::assertContains('author_confirmation_missing_or_stale', $blockedPreview->blockers);
        self::assertContains('review_acceptance_missing_or_stale', $blockedPreview->blockers);
        self::assertContains('unmarked_or_unresolved_sessions_present', $blockedPreview->blockers);
        self::assertContains('term_not_yet_ended', $blockedPreview->blockers);
        self::assertContains('unresolved_correction_request_present', $blockedPreview->blockers);
        self::assertContains('unreviewed_ai_inference_present', $blockedPreview->blockers);

        // Author cannot review own revision by default
        try {
            $service->decideReview(self::AUTHOR_A, self::SCHOOL_A, $v1->document_id, 1, $v1->content_sha256, $v1->source_binding_sha256, 'accepted');
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('reviewer_cannot_be_revision_author', $e->reason);
        }

        // Save clean v2 edited by EDITOR_B
        $v2 = $service->saveDraftVersion(
            callerService: 'school',
            operationId: 'op-app-v2',
            actorId: self::EDITOR_B,
            schoolId: self::SCHOOL_A,
            classId: self::CLASS_A,
            academicYearId: self::YEAR_A,
            termId: self::TERM_A,
            expectedRevision: 1,
            documentPayload: [
                'source_binding_sha256' => str_repeat('2', 64),
                'completeness' => 'complete',
                'validity' => 'current',
                'term_ended' => true,
                'unmarked_opportunities' => 0,
                'author_assertions' => [['kind' => 'correction_request', 'status' => 'resolved']],
                'ai_inferences' => [['summary' => 'trend', 'reviewed_by_human' => true]],
            ],
            policyInputs: $this->validPolicies(),
            subjectUserIds: [self::STUDENT_1],
        );

        $service->confirmByAuthor(self::AUTHOR_A, self::SCHOOL_A, $v2->document_id, 2, $v2->content_sha256);
        $service->decideReview(self::REVIEWER_C, self::SCHOOL_A, $v2->document_id, 2, $v2->content_sha256, $v2->source_binding_sha256, 'accepted');

        // Merged director account whose alias edited v2 is blocked from approving!
        $mergedPreview = $service->issueConfirmablePreview(self::MERGED_DIRECTOR, self::SCHOOL_A, $v2->document_id, 2, 'op-merged', $now);
        self::assertFalse($mergedPreview->confirmable);
        self::assertContains('approver_must_differ_from_editors', $mergedPreview->blockers);

        // Distinct DIRECTOR_D gets confirmable preview
        $preview = $service->issueConfirmablePreview(self::DIRECTOR_D, self::SCHOOL_A, $v2->document_id, 2, 'op-approve-v2', $now);
        self::assertTrue($preview->confirmable);

        // Expired preview is rejected
        try {
            $service->approveSchoolDocumentVersion(
                callerService: 'school',
                operationId: 'op-approve-v2',
                approverActorId: self::DIRECTOR_D,
                schoolId: self::SCHOOL_A,
                documentId: $v2->document_id,
                expectedRevision: 2,
                previewId: $preview->previewId,
                expectedBindingSha256: $preview->bindingSha256,
                expectedContentSha256: $v2->content_sha256,
                expectedSourceBindingSha256: $v2->source_binding_sha256,
                now: $now->addSeconds(301),
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('preview_expired', $e->reason);
        }

        // Source drift between preview and approve is rejected
        try {
            $service->approveSchoolDocumentVersion(
                callerService: 'school',
                operationId: 'op-approve-v2',
                approverActorId: self::DIRECTOR_D,
                schoolId: self::SCHOOL_A,
                documentId: $v2->document_id,
                expectedRevision: 2,
                previewId: $preview->previewId,
                expectedBindingSha256: $preview->bindingSha256,
                expectedContentSha256: $v2->content_sha256,
                expectedSourceBindingSha256: $v2->source_binding_sha256,
                now: $now->addSeconds(30),
                liveSourceBindingSha256: str_repeat('9', 64),
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('approval_source_binding_sha256_mismatch', $e->reason);
        }

        // Exact local approval succeeds
        $approved = $service->approveSchoolDocumentVersion(
            callerService: 'school',
            operationId: 'op-approve-v2',
            approverActorId: self::DIRECTOR_D,
            schoolId: self::SCHOOL_A,
            documentId: $v2->document_id,
            expectedRevision: 2,
            previewId: $preview->previewId,
            expectedBindingSha256: $preview->bindingSha256,
            expectedContentSha256: $v2->content_sha256,
            expectedSourceBindingSha256: $v2->source_binding_sha256,
            now: $now->addSeconds(30),
        );
        self::assertSame('applied', $approved['status']);
        self::assertSame('approve_school_document_version', $approved['effect']);
    }
}
