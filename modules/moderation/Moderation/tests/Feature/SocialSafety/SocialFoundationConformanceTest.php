<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\SocialSafety;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\SocialSafety\QualifyModKitSocialSafety;
use Moderation\Contracts\SocialSafety\ModKitSocialSafetyQualificationPort;
use Moderation\Tests\Support\SyntheticP12ModerationSocialWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12ModerationSocialWitnesses.php';

final class SocialFoundationConformanceTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_moderation_social_safety_fails_closed_by_default_and_qualifies_crisis_resilience_on_pg19(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('19.', $pgVersion);

        $defaultService = $this->app->make(QualifyModKitSocialSafety::class);
        try {
            $defaultService->evaluateSafetyAndCrisisResilience((string) Str::uuid(), 'post-1', 'soc_post', 'abuse', false);
            self::fail('Expected UnavailableModKitSocialSafetyQualification to fail closed');
        } catch (CapabilityUnavailable $e) {
            self::assertStringContainsString('moderation.social_safety.modkit_qualification', $e->getMessage());
        }

        $witness = new SyntheticP12ModerationSocialWitnesses;
        $this->app->instance(ModKitSocialSafetyQualificationPort::class, $witness);
        $this->app->forgetInstance(QualifyModKitSocialSafety::class);
        $service = $this->app->make(QualifyModKitSocialSafety::class);

        $decision = $service->evaluateSafetyAndCrisisResilience(
            schoolId: (string) Str::uuid(),
            targetRef: 'soc-post-crisis-99',
            targetType: 'soc_post',
            reportReason: 'crisis_self_harm',
            isCrisisSignal: true,
            aiAvailable: false,
            commerceAvailable: false,
        );
        self::assertTrue($decision->admitted);
        self::assertTrue($decision->crisisEscalated);
        self::assertTrue($decision->manualFallbackUsed);
        self::assertSame(SyntheticP12ModerationSocialWitnesses::WITNESS_KIND, $decision->witnessKind);
    }
}
