<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\SocialSafety;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\SocialSafety\QualifyModKitSocialSafety;
use Moderation\Contracts\SocialSafety\ModKitSocialSafetyQualificationPort;
use Moderation\Tests\Support\SyntheticP12ModerationSocialWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12ModerationSocialWitnesses.php';

final class SocialPrivacyCascadeTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_moderation_post_publication_safety_cascade_revokes_target_on_pg19(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('19.', $pgVersion);

        $witness = new SyntheticP12ModerationSocialWitnesses;
        $this->app->instance(ModKitSocialSafetyQualificationPort::class, $witness);
        $this->app->forgetInstance(QualifyModKitSocialSafety::class);
        $service = $this->app->make(QualifyModKitSocialSafety::class);

        $decision = $service->cascadePostPublicationRevoke((string) Str::uuid(), 'post-mod-cascade-1', 'privacy_consent_withdrawn', sanctionRevision: 5);
        self::assertTrue($decision->postPublicationRevoked);
        self::assertSame(5, $decision->sanctionRevision);
    }
}
