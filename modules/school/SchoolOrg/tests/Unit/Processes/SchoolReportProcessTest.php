<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Processes;

use Edufy\Runtime\CapabilityUnavailable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolProcessAuthorityPort;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolProcessNotificationPort;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolProcessPolicyPort;

final class SchoolReportProcessTest extends TestCase
{
    #[Test]
    public function default_school_process_ports_fail_closed(): void
    {
        try {
            (new UnavailableSchoolProcessAuthorityPort())->authorizeProcessAction('a', 's', 'class_term_report', 'start', []);
            self::fail('Expected CapabilityUnavailable.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('school_process_authority_unavailable', $e->reason);
        }

        try {
            (new UnavailableSchoolProcessPolicyPort())->validateProcessPolicy('s', 'class_term_report', 'tpl', 1, 'p', []);
            self::fail('Expected CapabilityUnavailable.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('school_process_policy_unavailable', $e->reason);
        }

        try {
            (new UnavailableSchoolProcessNotificationPort())->dispatchProcessNotification('s', 'p', 'r', 'k', 'idem', 'op', []);
            self::fail('Expected CapabilityUnavailable.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('school_process_notification_delivery_unavailable', $e->reason);
        }
    }
}
