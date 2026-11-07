<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\PublicCard;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Tests\Support\SyntheticPublicCardAuthorityWitness;

final class SchoolCardWithdrawalTest extends TestCase
{
    #[Test]
    public function non_admin_roles_and_commit_time_revocations_are_rejected(): void
    {
        $witness = new SyntheticPublicCardAuthorityWitness();
        $witness->grantSchoolAdmin('director-1', 'school-1', ['publish', 'withdraw'], 'director');
        $witness->grantSchoolAdmin('admin-revoked', 'school-1', ['publish', 'withdraw'], 'school-admin', 1, true);

        $directorDecision = $witness->authorizePublicCardMutation('director-1', 'school-1', 'publish');
        self::assertFalse($directorDecision['allowed']);

        $adminPre = $witness->authorizePublicCardMutation('admin-revoked', 'school-1', 'withdraw');
        self::assertTrue($adminPre['allowed']);

        $commitFence = $witness->verifyCommitTimeAuthority('admin-revoked', 'school-1', 'withdraw', 1);
        self::assertFalse($commitFence['allowed']);
        self::assertSame('commit_time_authority_revoked', $commitFence['reason']);
    }
}
