<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Tests\Support\SyntheticReportGovernanceWitness;

final class AttendanceReportPermissionsTest extends TestCase
{
    #[Test]
    public function contingent_or_general_roles_do_not_grant_report_actions_without_explicit_assignment(): void
    {
        $witness = new SyntheticReportGovernanceWitness();
        $witness->grantActor('actor-1', 'school-1', ['read'], ['teacher', 'contingent-reader']);

        $read = $witness->authorizePrincipalAndAction('actor-1', 'school-1', 'read', []);
        $approve = $witness->authorizePrincipalAndAction('actor-1', 'school-1', 'school_approve', []);
        $wrongSchool = $witness->authorizePrincipalAndAction('actor-1', 'school-2', 'read', []);

        self::assertTrue($read['allowed']);
        self::assertFalse($approve['allowed']);
        self::assertSame('action_not_granted:school_approve', $approve['reason']);
        self::assertFalse($wrongSchool['allowed']);
    }
}
