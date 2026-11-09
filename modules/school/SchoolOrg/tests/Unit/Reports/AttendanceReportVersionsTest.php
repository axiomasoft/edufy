<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Tests\Support\SyntheticReportGovernanceWitness;

final class AttendanceReportVersionsTest extends TestCase
{
    #[Test]
    public function policy_witness_rejects_withdrawn_policies_and_reports_hold_state(): void
    {
        $witness = new SyntheticReportGovernanceWitness();
        $witness->policiesApproved = false;
        $witness->policyRejectionReason = 'retention_policy_withdrawn';
        $witness->holdActive = true;

        $res = $witness->validatePolicyInputs('s-1', 'c-1', 'y-1', 't-1', []);
        self::assertFalse($res['allowed']);
        self::assertSame('retention_policy_withdrawn', $res['reason']);
        self::assertTrue($res['hold_active']);
    }
}
