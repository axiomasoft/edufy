<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Tests\Support\SyntheticReportGovernanceWitness;

final class AttendanceReportReconcileTest extends TestCase
{
    #[Test]
    public function merged_account_aliases_are_preserved_for_separation_of_duties_checks(): void
    {
        $witness = new SyntheticReportGovernanceWitness();
        $witness->grantActor(
            actorId: 'director-canonical',
            schoolId: 'school-1',
            allowedActions: ['school_approve', 'reconcile', 'status', 'cancel'],
            roles: ['director'],
            canonicalActorId: 'director-canonical',
            mergedAccountIds: ['old-author-alias'],
        );

        $decision = $witness->authorizePrincipalAndAction('director-canonical', 'school-1', 'school_approve', []);
        self::assertTrue($decision['allowed']);
        self::assertContains('old-author-alias', $decision['merged_account_ids']);
    }
}
