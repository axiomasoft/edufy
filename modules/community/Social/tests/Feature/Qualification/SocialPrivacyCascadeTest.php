<?php

declare(strict_types=1);

namespace Social\Tests\Feature\Qualification;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Social\Application\Qualification\ExecuteSocialPrivacyCascade;
use Social\Contracts\Qualification\SocialPrivacyCascadePort;
use Social\Tests\Support\SyntheticP12SocialWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12SocialWitnesses.php';

final class SocialPrivacyCascadeTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_social_privacy_cascade_retracts_post_and_respects_undisclosed_hold_on_pg19(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('19.', $pgVersion);

        $witness = new SyntheticP12SocialWitnesses;
        $this->app->instance(SocialPrivacyCascadePort::class, $witness);
        $this->app->forgetInstance(ExecuteSocialPrivacyCascade::class);
        $service = $this->app->make(ExecuteSocialPrivacyCascade::class);

        $schoolId = (string) Str::uuid();
        $subjectId = (string) Str::uuid();
        $result = $service->execute($schoolId, $subjectId, 'post-cascade-1', 'consent_withdrawn', sourceRevision: 1, underRetentionHold: true);
        self::assertTrue($result->cascadeCompleted);
        self::assertFalse($result->realtimeDelivered);
        self::assertSame('withdrawn_retained_under_hold_undisclosed', $result->publicationState);
    }
}
