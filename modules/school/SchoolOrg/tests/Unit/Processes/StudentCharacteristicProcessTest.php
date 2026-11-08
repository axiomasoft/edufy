<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Processes;

use Edufy\Runtime\CapabilityUnavailable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolProcessAuthorityPort;

final class StudentCharacteristicProcessTest extends TestCase
{
    #[Test]
    public function recipient_visibility_port_fails_closed_by_default(): void
    {
        $port = new UnavailableSchoolProcessAuthorityPort();
        try {
            $port->authorizeRecipientVisibility('guardian-1', 'student-1', 'school-1', 'school.characteristic.read');
            self::fail('Expected CapabilityUnavailable.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('school_process_recipient_visibility_unavailable', $e->reason);
        }
    }
}
