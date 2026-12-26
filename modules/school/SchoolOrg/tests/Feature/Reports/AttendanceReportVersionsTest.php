<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Reports;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\Test;
use SchoolOrg\Application\Reports\AttendanceReportGovernanceService;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\ReportAuthorityPort;
use SchoolOrg\Contracts\ReportPolicyPort;
use SchoolOrg\Domain\Models\AttendanceReportAudit;
use SchoolOrg\Domain\Models\AttendanceReportVersion;
use SchoolOrg\Tests\Support\SyntheticReportGovernanceWitness;

final class AttendanceReportVersionsTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string SCHOOL_A = '01960000-0000-7000-8000-000000000301';

    private const string CLASS_A = '01960000-0000-7000-8000-000000000302';

    private const string YEAR_A = '01960000-0000-7000-8000-000000000303';

    private const string TERM_A = '01960000-0000-7000-8000-000000000304';

    private const string AUTHOR_A = '01960000-0000-7000-8000-000000000305';

    private const string EDITOR_B = '01960000-0000-7000-8000-000000000306';

    private const string STUDENT_1 = '01960000-0000-7000-8000-000000000307';

    /**
     * @return array<string, mixed>
     */
    private function validPolicies(): array
    {
        return [
            'processing_basis_ref' => 'basis:school-attendance:v1',
            'retention_policy_revision' => 1,
            'subject_map_revision' => 1,
            'hold_policy_ref' => 'hold:standard:v1',
            'preview_policy_revision' => 1,
        ];
    }

    #[Test]
    public function persists_versioned_drafts_with_predecessor_hash_idempotent_replay_and_audit(): void
    {
        $witness = new SyntheticReportGovernanceWitness;
        $witness->grantActor(self::AUTHOR_A, self::SCHOOL_A, ['create', 'edit', 'read', 'reconcile']);
        $witness->grantActor(self::EDITOR_B, self::SCHOOL_A, ['edit', 'read']);
        $this->app->instance(ReportAuthorityPort::class, $witness);
        $this->app->instance(ReportPolicyPort::class, $witness);

        $service = $this->app->make(AttendanceReportGovernanceService::class);

        // Missing policy input is rejected before storage
        try {
            $service->saveDraftVersion(
                callerService: 'school',
                operationId: 'op-missing-policy',
                actorId: self::AUTHOR_A,
                schoolId: self::SCHOOL_A,
                classId: self::CLASS_A,
                academicYearId: self::YEAR_A,
                termId: self::TERM_A,
                expectedRevision: null,
                documentPayload: ['source_binding_sha256' => str_repeat('1', 64)],
                policyInputs: ['processing_basis_ref' => 'basis:1'],
                subjectUserIds: [self::STUDENT_1],
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertStringStartsWith('missing_policy_input:', $e->reason);
        }

        // Student name or third-party narrative in payload is rejected before storage
        try {
            $service->saveDraftVersion(
                callerService: 'school',
                operationId: 'op-pii',
                actorId: self::AUTHOR_A,
                schoolId: self::SCHOOL_A,
                classId: self::CLASS_A,
                academicYearId: self::YEAR_A,
                termId: self::TERM_A,
                expectedRevision: null,
                documentPayload: [
                    'source_binding_sha256' => str_repeat('1', 64),
                    'author_assertions' => [['student_name' => 'Ivan Ivanov']],
                ],
                policyInputs: $this->validPolicies(),
                subjectUserIds: [self::STUDENT_1],
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('third_party_or_student_name_in_author_assertion_forbidden', $e->reason);
        }

        // Revision 1 creation
        $v1 = $service->saveDraftVersion(
            callerService: 'school',
            operationId: 'op-create-v1',
            actorId: self::AUTHOR_A,
            schoolId: self::SCHOOL_A,
            classId: self::CLASS_A,
            academicYearId: self::YEAR_A,
            termId: self::TERM_A,
            expectedRevision: null,
            documentPayload: ['source_binding_sha256' => str_repeat('1', 64), 'summary' => 'v1'],
            policyInputs: $this->validPolicies(),
            subjectUserIds: [self::STUDENT_1],
        );
        self::assertSame(1, $v1->revision);
        self::assertNull($v1->predecessor_sha256);

        // Idempotent replay with same operation_id and identical payload returns v1 without creating v2
        $replayed = $service->saveDraftVersion(
            callerService: 'school',
            operationId: 'op-create-v1',
            actorId: self::AUTHOR_A,
            schoolId: self::SCHOOL_A,
            classId: self::CLASS_A,
            academicYearId: self::YEAR_A,
            termId: self::TERM_A,
            expectedRevision: null,
            documentPayload: ['source_binding_sha256' => str_repeat('1', 64), 'summary' => 'v1'],
            policyInputs: $this->validPolicies(),
            subjectUserIds: [self::STUDENT_1],
        );
        self::assertSame($v1->id, $replayed->id);

        // Replay with same operation_id but different payload fails with conflict
        try {
            $service->saveDraftVersion(
                callerService: 'school',
                operationId: 'op-create-v1',
                actorId: self::AUTHOR_A,
                schoolId: self::SCHOOL_A,
                classId: self::CLASS_A,
                academicYearId: self::YEAR_A,
                termId: self::TERM_A,
                expectedRevision: null,
                documentPayload: ['source_binding_sha256' => str_repeat('1', 64), 'summary' => 'tampered'],
                policyInputs: $this->validPolicies(),
                subjectUserIds: [self::STUDENT_1],
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('report_operation_idempotency_conflict', $e->reason);
        }

        // Revision 2 edit links predecessor_sha256 to v1.content_sha256
        $v2 = $service->saveDraftVersion(
            callerService: 'school',
            operationId: 'op-edit-v2',
            actorId: self::EDITOR_B,
            schoolId: self::SCHOOL_A,
            classId: self::CLASS_A,
            academicYearId: self::YEAR_A,
            termId: self::TERM_A,
            expectedRevision: 1,
            documentPayload: ['source_binding_sha256' => str_repeat('2', 64), 'summary' => 'v2'],
            policyInputs: $this->validPolicies(),
            subjectUserIds: [self::STUDENT_1],
        );
        self::assertSame(2, $v2->revision);
        self::assertSame($v1->content_sha256, $v2->predecessor_sha256);
        self::assertContains(self::EDITOR_B, $v2->editor_ids);

        // Stale expected_revision is rejected
        try {
            $service->saveDraftVersion(
                callerService: 'school',
                operationId: 'op-edit-stale',
                actorId: self::EDITOR_B,
                schoolId: self::SCHOOL_A,
                classId: self::CLASS_A,
                academicYearId: self::YEAR_A,
                termId: self::TERM_A,
                expectedRevision: 1,
                documentPayload: ['source_binding_sha256' => str_repeat('3', 64), 'summary' => 'stale'],
                policyInputs: $this->validPolicies(),
                subjectUserIds: [self::STUDENT_1],
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('report_revision_conflict', $e->reason);
        }

        // Lifecycle hold blocks purge, erasure restricts ordinary disclosure
        $witness->holdActive = true;
        try {
            $service->applyLifecycleAction(self::AUTHOR_A, self::SCHOOL_A, $v2->document_id, 'purge');
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('purge_blocked_by_active_legal_or_retention_hold', $e->reason);
        }

        $service->applyLifecycleAction(self::AUTHOR_A, self::SCHOOL_A, $v2->document_id, 'restrict_erasure');
        try {
            $service->readVersion(self::AUTHOR_A, self::SCHOOL_A, $v2->document_id);
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('report_disclosure_restricted_by_erasure', $e->reason);
        }

        $counts = $this->app->make(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL_A), fn () => [
            'versions' => AttendanceReportVersion::query()->where('document_id', $v2->document_id)->count(),
            'audits' => AttendanceReportAudit::query()->where('document_id', $v2->document_id)->count(),
        ]);
        self::assertSame(['versions' => 2, 'audits' => 2], $counts);
    }
}
