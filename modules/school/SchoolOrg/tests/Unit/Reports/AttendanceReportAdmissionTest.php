<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use Edufy\Runtime\CapabilityUnavailable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableReportAuthorityPort;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableReportPolicyPort;

final class AttendanceReportAdmissionTest extends TestCase
{
    #[Test]
    public function default_report_authority_port_fails_closed(): void
    {
        $port = new UnavailableReportAuthorityPort();
        try {
            $port->authorizePrincipalAndAction('actor-1', 'school-1', 'create', []);
            self::fail('Expected CapabilityUnavailable.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('current_report_principal_assignment_protocol_unavailable', $e->reason);
            self::assertStringContainsString('school.report.authority', $e->getMessage());
        }
    }

    #[Test]
    public function default_report_policy_port_fails_closed(): void
    {
        $port = new UnavailableReportPolicyPort();
        try {
            $port->validatePolicyInputs('school-1', 'class-1', 'year-1', 'term-1', []);
            self::fail('Expected CapabilityUnavailable.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('approved_report_policies_unavailable', $e->reason);
            self::assertStringContainsString('school.report.policy', $e->getMessage());
        }
    }
}
