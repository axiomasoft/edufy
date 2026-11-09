<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit\SocialSafety;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\SocialSafety\QualifyModKitSocialSafety;
use Moderation\Infrastructure\Unavailable\Domain\UnavailableModKitSocialSafetyQualification;
use Moderation\Tests\Support\SyntheticP12ModerationSocialWitnesses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12ModerationSocialWitnesses.php';

final class SocialFoundationConformanceTest extends TestCase
{
    public function test_unavailable_modkit_social_safety_fails_closed(): void
    {
        $service = new QualifyModKitSocialSafety(new UnavailableModKitSocialSafetyQualification);

        $this->expectException(CapabilityUnavailable::class);
        $service->evaluateSafetyAndCrisisResilience('school-1', 'post-1', 'soc_post', 'abuse', false);
    }

    public function test_modkit_crisis_and_report_resilience_when_ai_and_commerce_are_unavailable(): void
    {
        $witness = new SyntheticP12ModerationSocialWitnesses;
        $service = new QualifyModKitSocialSafety($witness);

        // Crisis signal when AI & Commerce are unavailable escalates via manual fallback and holds content
        $crisis = $service->evaluateSafetyAndCrisisResilience(
            schoolId: 'school-1',
            targetRef: 'post-crisis-1',
            targetType: 'soc_post',
            reportReason: 'acute_crisis_signal',
            isCrisisSignal: true,
            aiAvailable: false,
            commerceAvailable: false,
        );
        self::assertTrue($crisis->admitted);
        self::assertTrue($crisis->crisisEscalated);
        self::assertTrue($crisis->manualFallbackUsed);
        self::assertSame('crisis_held_for_immediate_human_review', $crisis->verdict);
        self::assertSame(SyntheticP12ModerationSocialWitnesses::WITNESS_KIND, $crisis->witnessKind);

        // Standard report during AI outage queues for manual moderation without auto-releasing
        $degraded = $service->evaluateSafetyAndCrisisResilience(
            schoolId: 'school-1',
            targetRef: 'msg-degraded-1',
            targetType: 'msg_message',
            reportReason: 'harassment',
            isCrisisSignal: false,
            aiAvailable: false,
            commerceAvailable: true,
        );
        self::assertSame('held_degraded_manual_queue', $degraded->verdict);
        self::assertTrue($degraded->manualFallbackUsed);
    }
}
