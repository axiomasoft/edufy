<?php

declare(strict_types=1);

namespace Social\Tests\Unit\Qualification;

use Edufy\Runtime\CapabilityUnavailable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Social\Application\Qualification\ExecuteSocialPrivacyCascade;
use Social\Infrastructure\Unavailable\Domain\UnavailableSocialPrivacyCascade;
use Social\Tests\Support\SyntheticP12SocialWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12SocialWitnesses.php';

final class SocialPrivacyCascadeTest extends TestCase
{
    public function test_unavailable_social_privacy_cascade_fails_closed(): void
    {
        $service = new ExecuteSocialPrivacyCascade(new UnavailableSocialPrivacyCascade);

        $this->expectException(CapabilityUnavailable::class);
        $service->execute('school-1', 'student-1', 'post-1', 'consent_withdrawn', 1);
    }

    public function test_privacy_cascade_retracts_visibility_enforces_revision_fence_and_never_discloses_on_hold(): void
    {
        $witness = new SyntheticP12SocialWitnesses;
        $service = new ExecuteSocialPrivacyCascade($witness);

        $cascaded = $service->execute('school-1', 'student-1', 'post-1', 'consent_withdrawn', sourceRevision: 2, underRetentionHold: false);
        self::assertTrue($cascaded->cascadeCompleted);
        self::assertFalse($cascaded->realtimeDelivered);
        self::assertSame('withdrawn_tombstoned', $cascaded->publicationState);

        // Hold retains internal evidence but never grants disclosure
        $heldCascade = $service->execute('school-1', 'student-1', 'post-2', 'moderation_revoked', sourceRevision: 3, underRetentionHold: true);
        self::assertTrue($heldCascade->cascadeCompleted);
        self::assertFalse($heldCascade->realtimeDelivered);
        self::assertSame('withdrawn_retained_under_hold_undisclosed', $heldCascade->publicationState);

        // Stale source revision is rejected
        $this->expectException(RuntimeException::class);
        $service->execute('school-1', 'student-1', 'post-2', 'erasure_requested', sourceRevision: 1, underRetentionHold: false);
    }
}
