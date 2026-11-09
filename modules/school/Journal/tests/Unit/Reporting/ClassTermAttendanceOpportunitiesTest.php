<?php

declare(strict_types=1);

namespace Journal\Tests\Unit\Reporting;

use Journal\Tests\Support\SessionProjectionFixture as F;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Application\Reports\UnavailableAttendanceObligationPolicy;
use SchoolOrg\Contracts\AttendanceObligationPolicyUnavailable;
use SchoolOrg\Contracts\AttendanceOpportunitiesUnavailable;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunities;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Tests\Support\SyntheticAttendanceObligationPolicyWitness;

final class ClassTermAttendanceOpportunitiesTest extends TestCase
{
    public function test_default_obligation_policy_fails_closed_when_complete_qualification_is_required(): void
    {
        $context = F::context();
        $teaching = F::teaching($context);
        $memberships = new ClassTermGroupMembershipIntervals($teaching, [], F::TIME, F::TIME);
        $policy = new UnavailableAttendanceObligationPolicy;

        $gaps = $policy->qualifySubgroupPartition($context, $teaching, $memberships, [], [], false);
        self::assertContains('dated_roster_intersection_and_obligation_policy_unqualified', $gaps);

        $this->expectException(AttendanceObligationPolicyUnavailable::class);
        $this->expectExceptionMessage('approved_obligation_and_exemption_policy_unavailable');

        $policy->qualifySubgroupPartition($context, $teaching, $memberships, [], [], true);
    }

    public function test_synthetic_obligation_policy_witness_verifies_subgroup_partition_and_exemptions(): void
    {
        $context = F::context();
        $groupA = ['id' => F::id(30), 'school_id' => F::id(1), 'class_id' => F::id(2), 'academic_year_id' => F::id(3), 'kind' => 'language', 'is_active' => true, 'created_at' => F::TIME, 'updated_at' => F::TIME];
        $groupB = ['id' => F::id(31), 'school_id' => F::id(1), 'class_id' => F::id(2), 'academic_year_id' => F::id(3), 'kind' => 'language', 'is_active' => true, 'created_at' => F::TIME, 'updated_at' => F::TIME];
        $subjectA = [...F::subject(), 'id' => F::id(10), 'class_id' => null, 'group_id' => $groupA['id']];
        $subjectB = [...F::subject(), 'id' => F::id(12), 'class_id' => null, 'group_id' => $groupB['id']];
        $teaching = F::teaching($context, [$groupA, $groupB], [$subjectA, $subjectB]);

        $student = F::id(60);
        // Student assigned to both parallel subgroups on 2025-09-05 => ambiguous partition
        $memberships = new ClassTermGroupMembershipIntervals(
            teaching: $teaching,
            intervals: [
                ['id' => F::id(70), 'school_id' => F::id(1), 'group_id' => $groupA['id'], 'student_id' => $student, 'joined_at' => '2025-09-01', 'left_at' => null, 'created_at' => F::TIME, 'updated_at' => F::TIME],
                ['id' => F::id(71), 'school_id' => F::id(1), 'group_id' => $groupB['id'], 'student_id' => $student, 'joined_at' => '2025-09-01', 'left_at' => null, 'created_at' => F::TIME, 'updated_at' => F::TIME],
            ],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );

        $witness = new SyntheticAttendanceObligationPolicyWitness;
        $held = [[
            'id' => F::id(20),
            'class_subject_id' => $subjectA['id'],
            'group_id' => $groupA['id'],
            'date' => '2025-09-05',
            'status' => 'held',
            'applicability' => 'class_group',
        ]];

        $gaps = $witness->qualifySubgroupPartition(
            context: $context,
            teaching: $teaching,
            memberships: $memberships,
            activeStudentsByDate: ['2025-09-05' => [$student]],
            heldSessions: $held,
            requireComplete: false,
        );
        self::assertSame(['subgroup_partition_ambiguous'], $gaps);

        // Exemption evaluation for verified leave interval
        $witness->verifiedExemptionLeaveIds = [F::id(80)];
        $eval = $witness->evaluateOpportunity(
            context: $context,
            session: $held[0],
            studentId: $student,
            studentLeaveIntervals: [['id' => F::id(80), 'starts_at' => '2025-09-01', 'ended_at' => null]],
            requireComplete: true,
        );
        self::assertSame('exempted', $eval);
    }

    public function test_opportunities_value_object_orders_rows_and_computes_deterministic_revision(): void
    {
        $context = F::context();
        $cut = new ReportingCaptureCut(F::id(90), '20');
        $oppA = [
            'session_id' => F::id(20),
            'student_id' => F::id(60),
            'date' => '2025-09-05',
            'class_subject_id' => F::id(10),
            'group_id' => null,
            'status' => 'present',
            'excuse_type' => null,
        ];
        $oppB = [
            'session_id' => F::id(20),
            'student_id' => F::id(61),
            'date' => '2025-09-05',
            'class_subject_id' => F::id(10),
            'group_id' => null,
            'status' => 'unmarked',
            'excuse_type' => null,
        ];
        $counts = [
            'expected' => 2,
            'present' => 1,
            'late' => 0,
            'remote' => 0,
            'absent' => 0,
            'excused' => 0,
            'unmarked' => 1,
            'held_sessions' => 1,
            'cancelled_sessions' => 0,
            'unresolved_planned_sessions' => 0,
        ];
        $breakdown = [
            'present' => 1,
            'late' => 0,
            'remote' => 0,
            'absent_unexcused' => 0,
            'absent_excused' => 0,
            'absent_illness' => 0,
            'unmarked' => 1,
            'exempted' => 0,
        ];

        $one = new ClassTermAttendanceOpportunities(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'teaching:v1',
            membershipRevision: 'membership:v1',
            rosterRevision: 'roster:v1',
            schoolOrgFrontierRevision: 'org_frontier:v1',
            contingentFrontierRevision: 'cnt_frontier:v1',
            materializationClosureRevision: 'closure:v1',
            sessionInventoryRevision: 'inventory:v1',
            policyRevision: 'policy:v1',
            captureCut: $cut,
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            counts: $counts,
            statusBreakdown: $breakdown,
            opportunities: [$oppB, $oppA],
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.opportunities.cp.v1',
            missingInput: null,
            gaps: [],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );

        $two = new ClassTermAttendanceOpportunities(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'teaching:v1',
            membershipRevision: 'membership:v1',
            rosterRevision: 'roster:v1',
            schoolOrgFrontierRevision: 'org_frontier:v1',
            contingentFrontierRevision: 'cnt_frontier:v1',
            materializationClosureRevision: 'closure:v1',
            sessionInventoryRevision: 'inventory:v1',
            policyRevision: 'policy:v1',
            captureCut: $cut,
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            counts: $counts,
            statusBreakdown: $breakdown,
            opportunities: [$oppA, $oppB],
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.opportunities.cp.v1',
            missingInput: null,
            gaps: [],
            observedAt: F::TIME,
            fetchedAt: '2026-11-05T19:00:00.000000Z',
        );

        self::assertSame($one->revision, $two->revision);
        self::assertTrue($one->isComplete());

        $this->expectException(AttendanceOpportunitiesUnavailable::class);
        $this->expectExceptionMessage('duplicate_student_session_opportunity');

        new ClassTermAttendanceOpportunities(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'teaching:v1',
            membershipRevision: 'membership:v1',
            rosterRevision: 'roster:v1',
            schoolOrgFrontierRevision: 'org_frontier:v1',
            contingentFrontierRevision: 'cnt_frontier:v1',
            materializationClosureRevision: 'closure:v1',
            sessionInventoryRevision: 'inventory:v1',
            policyRevision: 'policy:v1',
            captureCut: $cut,
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            counts: $counts,
            statusBreakdown: $breakdown,
            opportunities: [$oppA, $oppA],
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.opportunities.cp.v1',
            missingInput: null,
            gaps: [],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );
    }
}
