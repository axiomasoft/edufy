<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Reports;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\Test;
use SchoolOrg\Application\Reports\AttendanceReportGovernanceService;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\ReportAuthorityPort;
use SchoolOrg\Contracts\ReportPolicyPort;
use SchoolOrg\Tests\Support\SyntheticReportGovernanceWitness;

final class AttendanceReportPermissionsTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string SCHOOL_A = '01960000-0000-7000-8000-000000000201';

    private const string SCHOOL_B = '01960000-0000-7000-8000-000000000202';

    private const string CLASS_A = '01960000-0000-7000-8000-000000000203';

    private const string YEAR_A = '01960000-0000-7000-8000-000000000204';

    private const string TERM_A = '01960000-0000-7000-8000-000000000205';

    private const string ADMIN_A = '01960000-0000-7000-8000-000000000206';

    private const string AUTHOR_A = '01960000-0000-7000-8000-000000000207';

    private const string TEACHER_OTHER = '01960000-0000-7000-8000-000000000208';

    #[Test]
    public function enforces_object_scoped_assignments_revision_bumps_and_revocation(): void
    {
        $witness = new SyntheticReportGovernanceWitness;
        $witness->grantActor(self::ADMIN_A, self::SCHOOL_A, ['assign', 'read'], ['director']);
        $witness->grantActor(self::AUTHOR_A, self::SCHOOL_A, ['create', 'read', 'edit'], ['homeroom']);
        $witness->grantActor(self::TEACHER_OTHER, self::SCHOOL_A, [], ['teacher']);
        $this->app->instance(ReportAuthorityPort::class, $witness);
        $this->app->instance(ReportPolicyPort::class, $witness);

        $service = $this->app->make(AttendanceReportGovernanceService::class);

        // Unassigned teacher in same school is denied report create/read
        try {
            $service->admitAction(self::TEACHER_OTHER, self::SCHOOL_A, 'create', ['class_id' => self::CLASS_A]);
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('action_not_granted:create', $e->reason);
        }

        // Cross-school access is denied
        try {
            $service->admitAction(self::AUTHOR_A, self::SCHOOL_B, 'read', ['class_id' => self::CLASS_A]);
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('principal_or_school_scope_denied', $e->reason);
        }

        // Assign role and bump revision on revocation
        $a1 = $service->assignRole(
            adminActorId: self::ADMIN_A,
            schoolId: self::SCHOOL_A,
            classId: self::CLASS_A,
            academicYearId: self::YEAR_A,
            termId: self::TERM_A,
            targetActorId: self::AUTHOR_A,
            role: 'author',
            allowedActions: ['create', 'edit', 'read'],
        );
        self::assertSame(1, $a1->assignment_revision);
        self::assertNull($a1->revoked_at);

        $revoked = $service->revokeAssignment(self::ADMIN_A, self::SCHOOL_A, $a1->id);
        self::assertSame(2, $revoked->assignment_revision);
        self::assertNotNull($revoked->revoked_at);
    }
}
