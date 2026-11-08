<?php

declare(strict_types=1);

namespace Social\Tests\Unit\Qualification;

use Edufy\Runtime\CapabilityUnavailable;
use PHPUnit\Framework\TestCase;
use Social\Application\Qualification\QualifySocialFoundationConformance;
use Social\Infrastructure\Unavailable\Domain\UnavailableSocKitFoundationQualification;
use Social\Tests\Support\SyntheticP12SocialWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12SocialWitnesses.php';

final class SocialFoundationConformanceTest extends TestCase
{
    public function test_unavailable_sockit_foundation_qualification_fails_closed(): void
    {
        $service = new QualifySocialFoundationConformance(new UnavailableSocKitFoundationQualification);

        $this->expectException(CapabilityUnavailable::class);
        $service->evaluatePrescreenAndPublish('school-1', 'author-1', 'post-1', 'class_wall', 'school_only', 'approved');
    }

    public function test_sockit_prescreen_publish_report_resilience_and_foundation_p55_predicates(): void
    {
        $witness = new SyntheticP12SocialWitnesses;
        $service = new QualifySocialFoundationConformance($witness);

        // Held or unavailable prescreen blocks publication and realtime broadcast
        $held = $service->evaluatePrescreenAndPublish('school-1', 'author-1', 'post-held', 'class_wall', 'school_only', 'held', aiAvailable: false, commerceAvailable: false);
        self::assertTrue($held->conforms);
        self::assertSame('held_pending_review', $held->publicationState);
        self::assertFalse($held->realtimeDelivered);
        self::assertTrue($held->aiDegradedResilient);
        self::assertTrue($held->commerceDegradedResilient);
        self::assertSame(SyntheticP12SocialWitnesses::WITNESS_KIND, $held->witnessKind);

        // Approved prescreen publishes and delivers to realtime
        $approved = $service->evaluatePrescreenAndPublish('school-1', 'author-1', 'post-ok', 'class_wall', 'school_only', 'approved');
        self::assertSame('published', $approved->publicationState);
        self::assertTrue($approved->realtimeDelivered);

        // Social report succeeds resiliently even when AI and Commerce are down
        $report = $service->evaluateReportAndRealtimeResilience('school-1', 'reporter-1', 'post-ok', 'bullying_concern', aiAvailable: false, commerceAvailable: false);
        self::assertSame('report_accepted_resilient', $report->status);
        self::assertTrue($report->aiDegradedResilient);
        self::assertTrue($report->commerceDegradedResilient);
        self::assertFalse($report->replayed);

        $reportReplay = $service->evaluateReportAndRealtimeResilience('school-1', 'reporter-1', 'post-ok', 'bullying_concern', aiAvailable: false, commerceAvailable: false);
        self::assertTrue($reportReplay->replayed);

        // FOUNDATION P5.5: minor without guardian consent or with public scope is denied
        $p55NoConsent = $service->verifyFoundationP55('school-1', 'post-minor-1', 'child', guardianConsentGranted: false, floorScope: 'school_only');
        self::assertFalse($p55NoConsent->conforms);
        self::assertSame('minor_guardian_consent_missing', $p55NoConsent->reason);

        $p55Public = $service->verifyFoundationP55('school-1', 'post-minor-2', 'teen', guardianConsentGranted: true, floorScope: 'public');
        self::assertFalse($p55Public->conforms);
        self::assertSame('minor_public_scope_forbidden', $p55Public->reason);

        $p55Valid = $service->verifyFoundationP55('school-1', 'post-minor-3', 'teen', guardianConsentGranted: true, floorScope: 'school_only');
        self::assertTrue($p55Valid->conforms);
        self::assertSame('p55_privacy_floor_satisfied', $p55Valid->status);
    }
}
