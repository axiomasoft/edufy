<?php

declare(strict_types=1);

namespace Social\Tests\Feature\Qualification;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Social\Application\Qualification\QualifySocialFoundationConformance;
use Social\Contracts\Qualification\SocKitFoundationQualificationPort;
use Social\Tests\Support\SyntheticP12SocialWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12SocialWitnesses.php';

final class SocialFoundationConformanceTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_social_foundation_conformance_fails_closed_by_default_and_qualifies_on_pg19(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('19.', $pgVersion);

        $defaultService = $this->app->make(QualifySocialFoundationConformance::class);
        try {
            $defaultService->evaluatePrescreenAndPublish((string) Str::uuid(), (string) Str::uuid(), 'post-1', 'class_wall', 'school_only', 'approved');
            self::fail('Expected UnavailableSocKitFoundationQualification to fail closed');
        } catch (CapabilityUnavailable $e) {
            self::assertStringContainsString('community.social.sockit_foundation_qualification', $e->getMessage());
        }

        $witness = new SyntheticP12SocialWitnesses;
        $this->app->instance(SocKitFoundationQualificationPort::class, $witness);
        $this->app->forgetInstance(QualifySocialFoundationConformance::class);
        $service = $this->app->make(QualifySocialFoundationConformance::class);

        $schoolId = (string) Str::uuid();
        $decision = $service->evaluateReportAndRealtimeResilience($schoolId, (string) Str::uuid(), 'post-safety-1', 'self_harm_signal', aiAvailable: false, commerceAvailable: false);
        self::assertTrue($decision->conforms);
        self::assertTrue($decision->aiDegradedResilient);
        self::assertTrue($decision->commerceDegradedResilient);
        self::assertSame(SyntheticP12SocialWitnesses::WITNESS_KIND, $decision->witnessKind);
    }
}
