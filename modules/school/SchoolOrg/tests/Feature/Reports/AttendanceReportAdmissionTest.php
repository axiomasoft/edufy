<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Reports;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use SchoolOrg\Application\Reports\AttendanceReportGovernanceService;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\GroupMembershipIntervalsUnavailable;
use SchoolOrg\Contracts\ReportAuthorityPort;
use SchoolOrg\Contracts\ReportPolicyPort;
use SchoolOrg\Tests\Support\SyntheticReportGovernanceWitness;

final class AttendanceReportAdmissionTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string SCHOOL_A = '01960000-0000-7000-8000-000000000101';

    private const string CLASS_A = '01960000-0000-7000-8000-000000000102';

    private const string YEAR_A = '01960000-0000-7000-8000-000000000103';

    private const string TERM_A = '01960000-0000-7000-8000-000000000104';

    private const string ACTOR_A = '01960000-0000-7000-8000-000000000105';

    #[Test]
    public function default_production_wiring_fails_closed_before_report_io(): void
    {
        $service = $this->app->make(AttendanceReportGovernanceService::class);

        try {
            $service->admitAction(self::ACTOR_A, self::SCHOOL_A, 'create', ['class_id' => self::CLASS_A]);
            self::fail('Expected CapabilityUnavailable.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('current_report_principal_assignment_protocol_unavailable', $e->reason);
        }
    }

    #[Test]
    public function rejects_body_flags_wrong_audience_delegation_and_transaction_wrapped_authority_io(): void
    {
        $witness = new SyntheticReportGovernanceWitness;
        $witness->grantActor(self::ACTOR_A, self::SCHOOL_A, ['create', 'read']);
        $this->app->instance(ReportAuthorityPort::class, $witness);
        $this->app->instance(ReportPolicyPort::class, $witness);

        $service = $this->app->make(AttendanceReportGovernanceService::class);

        // Positive admission outside SQL transaction
        $decision = $service->admitAction(self::ACTOR_A, self::SCHOOL_A, 'create', ['class_id' => self::CLASS_A]);
        self::assertTrue($decision['allowed']);

        // Body-supplied allow/permissions flags rejected
        try {
            $service->admitAction(self::ACTOR_A, self::SCHOOL_A, 'create', [], ['allow' => true]);
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('body_supplied_authority_flags_forbidden', $e->reason);
        }

        // Wrong audience rejected
        try {
            $service->admitAction(self::ACTOR_A, self::SCHOOL_A, 'create', [], ['audience' => 'public']);
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('invalid_credential_audience', $e->reason);
        }

        // Delegation / substituted actor rejected
        try {
            $service->admitAction(self::ACTOR_A, self::SCHOOL_A, 'create', [], ['acting_as' => 'other']);
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('delegated_or_substituted_actor_forbidden', $e->reason);
        }

        // Authority check inside SQL transaction forbidden
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('report_authority_check_inside_transaction_forbidden');
        $this->app->make(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL_A), function () use ($service): void {
            DB::transaction(fn () => $service->admitAction(self::ACTOR_A, self::SCHOOL_A, 'create', []));
        });
    }

    #[Test]
    public function independent_source_admissions_do_not_escalate_across_roster_membership_or_session(): void
    {
        $witness = new SyntheticReportGovernanceWitness;
        $witness->sourceAdmissions['roster'] = true;
        $this->app->instance(ReportAuthorityPort::class, $witness);
        $this->app->instance(ReportPolicyPort::class, $witness);
        $this->app->bind(AttendanceRosterReadAdmission::class, fn () => $witness);

        $service = $this->app->make(AttendanceReportGovernanceService::class);
        $ctx = new ClassTermContext(
            selection: new ClassTermSelection(
                schoolId: self::SCHOOL_A,
                classId: self::CLASS_A,
                academicYearId: self::YEAR_A,
                termId: self::TERM_A,
            ),
            facts: [
                'term' => ['term_type' => 'quarter', 'number' => 1, 'starts_on' => '2026-09-01', 'ends_on' => '2026-10-25'],
                'class' => ['grade' => 5],
                'school' => ['timezone' => 'Europe/Moscow'],
            ],
            observedAt: '2026-10-26T00:00:00Z',
            fetchedAt: '2026-10-26T00:00:00Z',
        );

        // Roster admission granted -> succeeds
        $service->assertIndependentSourceAdmission('roster', self::ACTOR_A, $ctx);

        // Group membership and session admissions remain independent & unavailable
        $this->expectException(GroupMembershipIntervalsUnavailable::class);
        $this->expectExceptionMessage('report_group_membership_read_admission_unavailable');
        $service->assertIndependentSourceAdmission('group_membership', self::ACTOR_A, $ctx);
    }
}
