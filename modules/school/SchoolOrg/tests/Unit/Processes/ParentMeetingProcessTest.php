<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Processes;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Tests\Support\SyntheticSchoolProcessWitness;

final class ParentMeetingProcessTest extends TestCase
{
    #[Test]
    public function synthetic_process_witness_enforces_guardian_visibility_per_student_and_school(): void
    {
        $witness = new SyntheticSchoolProcessWitness();
        $witness->setRecipientVisibility('guardian-ok', 'student-1', 'school-1', true, true);
        $witness->setRecipientVisibility('guardian-revoked', 'student-1', 'school-1', false, false, 'guardian_revoked');

        self::assertTrue($witness->authorizeRecipientVisibility('guardian-ok', 'student-1', 'school-1', 'invite')['allowed']);
        self::assertFalse($witness->authorizeRecipientVisibility('guardian-revoked', 'student-1', 'school-1', 'invite')['allowed']);
        self::assertFalse($witness->authorizeRecipientVisibility('guardian-ok', 'student-2', 'school-1', 'invite')['allowed']);
    }
}
