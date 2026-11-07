<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit\SocialSafety;

use Moderation\Application\SocialSafety\QualifyModKitSocialSafety;
use Moderation\Tests\Support\SyntheticP12ModerationSocialWitnesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12ModerationSocialWitnesses.php';

final class SocialPrivacyCascadeTest extends TestCase
{
    public function test_post_publication_moderation_and_privacy_cascade_enforces_monotonic_sanction_revision(): void
    {
        $witness = new SyntheticP12ModerationSocialWitnesses;
        $service = new QualifyModKitSocialSafety($witness);

        $revoked = $service->cascadePostPublicationRevoke('school-1', 'post-1', 'verdict_revoked', sanctionRevision: 2);
        self::assertTrue($revoked->postPublicationRevoked);
        self::assertSame('revoked_post_publication', $revoked->verdict);
        self::assertSame(2, $revoked->sanctionRevision);
        self::assertFalse($revoked->replayed);

        // Exact retry is idempotent
        $replay = $service->cascadePostPublicationRevoke('school-1', 'post-1', 'verdict_revoked', sanctionRevision: 2);
        self::assertTrue($replay->replayed);

        // Stale revision fails closed
        $this->expectException(RuntimeException::class);
        $service->cascadePostPublicationRevoke('school-1', 'post-1', 'sanction_issued', sanctionRevision: 1);
    }
}
