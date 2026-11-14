<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use Carbon\CarbonImmutable;
use ContentStudio\Application\Knowledge\Legal\ApproveSource;
use ContentStudio\Application\Knowledge\Legal\SubmitForLegalReview;
use ContentStudio\Application\Knowledge\Rights\MaterialRightsLifecycleService;
use ContentStudio\Application\Ports\Knowledge\MaterialOriginalCustodyPort;
use ContentStudio\Application\Ports\Knowledge\MaterialRightsAuthorityPort;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Knowledge\Enums\KbEditionKind;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbMaterialProcessingAttempt;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Tests\Support\KbComponentCapabilities;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use ContentStudio\Tests\Support\SyntheticAzguardMaterialRightsAuthority;
use ContentStudio\Tests\Support\SyntheticVaulterMaterialOriginalCustody;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;

require_once __DIR__.'/../Support/KbOwnerFixture.php';
require_once __DIR__.'/../Support/SyntheticMaterialRightsFixtures.php';

use function ContentStudio\Tests\Support\publishKbOwnerEntry;

final class MaterialRightsExpiryTest extends ServiceTestCase
{
    use KbOwnerFixture;

    private const string ACTOR = '01920000-0000-7000-8000-0000000000b1';

    private const string REVIEWER = '01920000-0000-7000-8000-0000000000b2';

    private SyntheticVaulterMaterialOriginalCustody $vaulterWitness;

    private SyntheticAzguardMaterialRightsAuthority $azguardWitness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectKbOwner();
        $this->enableKbComponentCapabilities(KbComponentCapabilities::SOURCE_LEGAL_IDS);
        $this->app->instance(PublicationPrescreen::class, new KbPrescreenFixture);

        $this->vaulterWitness = new SyntheticVaulterMaterialOriginalCustody;
        $this->azguardWitness = new SyntheticAzguardMaterialRightsAuthority;
        $this->azguardWitness->allowReviewer(self::REVIEWER);
        $this->app->instance(MaterialOriginalCustodyPort::class, $this->vaulterWitness);
        $this->app->instance(MaterialRightsAuthorityPort::class, $this->azguardWitness);
    }

    protected function tearDown(): void
    {
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public function test_expiry_window_revocation_and_reapproval_enforce_freshness_across_resolver_and_gate(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            config(['cache.default' => 'array']);
            $source = $this->createApprovedSource();
            $service = app(MaterialRightsLifecycleService::class);

            $fileVersionId = '01920000-0000-7000-8000-000000000301';
            $sha = hash('sha256', 'history-9-v1');
            $this->vaulterWitness->registerVersion($fileVersionId, 1, $sha, 32_768, 'application/pdf');

            $original = $service->bindOriginal([
                'operation_id' => '01920000-0000-7000-8000-000000000310',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'file_version_id' => $fileVersionId,
                'version_number' => 1,
                'sha256' => $sha,
                'size_bytes' => 32_768,
                'content_type' => 'application/pdf',
                'actor_id' => self::ACTOR,
            ]);

            $effectiveFrom = CarbonImmutable::now('UTC')->subMinutes(30);
            $expiresAt = CarbonImmutable::now('UTC')->addMinutes(30);

            $rev1 = $service->recordRightsRevision([
                'operation_id' => '01920000-0000-7000-8000-000000000311',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'original_id' => $original->id,
                'expected_predecessor_revision' => null,
                'reviewer_id' => self::REVIEWER,
                'evidence_ref' => 'vaulter:contract-doc:2026-03',
                'rights_basis' => 'publisher_license',
                'basis_reference' => 'License #RU-2026-301',
                'processing_policy_ref' => 'azguard:policy:kb-processing',
                'processing_policy_revision' => '2026.1',
                'allowed_actions' => ['acquisition.storage', 'ocr.extraction', 'transformation.publication', 'lesson.read'],
                'allowed_purposes' => ['knowledge.publication'],
                'allowed_audiences' => ['student'],
                'age_min' => 10,
                'age_max' => 16,
                'allowed_regions' => ['RU'],
                'effective_from' => $effectiveFrom,
                'expires_at' => $expiresAt,
            ]);

            // Boundary evaluation before effective_from, at effective_from, before expires_at, at exact expires_at
            self::assertSame(
                'rights_not_yet_effective',
                $service->evaluateProcessing($source->id, 'transformation.publication', ['at' => $effectiveFrom->subSecond()])->reason,
            );
            self::assertTrue(
                $service->evaluateProcessing($source->id, 'transformation.publication', ['at' => $effectiveFrom])->allowed,
            );
            self::assertTrue(
                $service->evaluateProcessing($source->id, 'transformation.publication', ['at' => $expiresAt->subSecond()])->allowed,
            );
            self::assertSame(
                'rights_expired',
                $service->evaluateProcessing($source->id, 'transformation.publication', ['at' => $expiresAt])->reason,
            );

            $entry = publishKbOwnerEntry(['source_id' => $source->id, 'created_by' => self::ACTOR]);
            $resolver = app(KbResolverPort::class);
            $context = new KbContext(scopeIds: [], studentAge: 12);

            // Populate positive resolution cache
            self::assertSame($entry->id, $resolver->resolve($entry->topic_id, $context)->entries[0]->entryId);

            // Travel past expires_at -> gate and cached resolver immediately deny without manual revocation
            $this->travelTo($expiresAt->addSecond());
            self::assertFalse(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            self::assertSame('material_rights_not_current', app(LegalPublicationGate::class)->isCleared($entry->id)->reason);
            self::assertSame([], $resolver->resolve($entry->topic_id, $context)->entries);
            $this->travelBack();

            // Explicit revocation of rev1 is idempotent on same operation_id and blocks gate/resolver
            $revokeCmd = [
                'operation_id' => '01920000-0000-7000-8000-000000000312',
                'source_id' => $source->id,
                'rights_revision' => 1,
                'actor_id' => self::REVIEWER,
                'reason' => 'Rightsholder terminated license early',
            ];
            $revoked = $service->revokeRightsRevision($revokeCmd);
            self::assertSame('revoked', $revoked->status);
            self::assertSame(self::REVIEWER, $revoked->revoked_by);
            self::assertNotNull($revoked->revoked_at);

            $revokeReplay = $service->revokeRightsRevision($revokeCmd);
            self::assertSame($revoked->id, $revokeReplay->id);

            self::assertSame('rights_revoked', $service->evaluateProcessing($source->id, 'transformation.publication')->reason);
            self::assertFalse(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            self::assertSame([], $resolver->resolve($entry->topic_id, $context)->entries);

            // Reapproval requires a new rights_revision (2) and preserves revoked revision 1 intact
            $rev2 = $service->recordRightsRevision([
                'operation_id' => '01920000-0000-7000-8000-000000000313',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'original_id' => $original->id,
                'expected_predecessor_revision' => 1,
                'reviewer_id' => self::REVIEWER,
                'evidence_ref' => 'vaulter:contract-doc:2026-04-renewed',
                'rights_basis' => 'publisher_license',
                'basis_reference' => 'Renewed License #RU-2026-302',
                'processing_policy_ref' => 'azguard:policy:kb-processing',
                'processing_policy_revision' => '2026.1',
                'allowed_actions' => ['acquisition.storage', 'transformation.publication', 'lesson.read'],
                'allowed_purposes' => ['knowledge.publication'],
                'allowed_audiences' => ['student'],
                'age_min' => 10,
                'age_max' => 16,
                'allowed_regions' => ['RU'],
                'effective_from' => CarbonImmutable::now('UTC')->subMinute(),
                'expires_at' => CarbonImmutable::now('UTC')->addYear(),
            ]);

            self::assertSame(2, $rev2->rights_revision);
            self::assertSame($rev1->id, $rev2->predecessor_id);
            self::assertSame('revoked', $rev1->fresh()->status);
            self::assertTrue(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            self::assertSame($entry->id, $resolver->resolve($entry->topic_id, $context)->entries[0]->entryId);
        });
    }

    public function test_in_flight_processing_withholds_output_when_rights_expire_or_are_revoked_before_commit(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $source = $this->createApprovedSource();
            $service = app(MaterialRightsLifecycleService::class);

            $fileVersionId = '01920000-0000-7000-8000-000000000320';
            $sha = hash('sha256', 'in-flight-ocr-material');
            $this->vaulterWitness->registerVersion($fileVersionId, 1, $sha, 16_384, 'application/pdf');

            $original = $service->bindOriginal([
                'operation_id' => '01920000-0000-7000-8000-000000000321',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'file_version_id' => $fileVersionId,
                'version_number' => 1,
                'sha256' => $sha,
                'size_bytes' => 16_384,
                'content_type' => 'application/pdf',
                'actor_id' => self::ACTOR,
            ]);

            $now = CarbonImmutable::now('UTC');
            $expiresAt = $now->addMinutes(10);

            $service->recordRightsRevision([
                'operation_id' => '01920000-0000-7000-8000-000000000322',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'original_id' => $original->id,
                'expected_predecessor_revision' => null,
                'reviewer_id' => self::REVIEWER,
                'evidence_ref' => 'vaulter:contract-doc:2026-05',
                'rights_basis' => 'publisher_license',
                'basis_reference' => 'License #RU-2026-320',
                'processing_policy_ref' => 'azguard:policy:kb-processing',
                'processing_policy_revision' => '2026.1',
                'allowed_actions' => ['acquisition.storage', 'ocr.extraction', 'model.inference'],
                'allowed_purposes' => ['knowledge.publication'],
                'allowed_audiences' => ['student'],
                'age_min' => 10,
                'age_max' => 16,
                'allowed_regions' => ['RU'],
                'effective_from' => $now->subMinute(),
                'expires_at' => $expiresAt,
            ]);

            // Start 2 in-flight jobs while rights are active
            $attemptExpired = $service->startProcessing([
                'operation_id' => '01920000-0000-7000-8000-000000000323',
                'source_id' => $source->id,
                'action' => 'ocr.extraction',
                'purpose' => 'knowledge.publication',
                'region' => 'RU',
                'actor_id' => self::ACTOR,
                'started_at' => $now,
            ]);
            self::assertSame('in_progress', $attemptExpired->status);

            // Attempt 1 finishes at exact expires_at instant -> withheld_expired without disclosing result_ref
            $completedExpired = $service->completeProcessing(
                operationId: $attemptExpired->id,
                resultRef: 'vaulter:derivative:ocr-output-1',
                completedAt: $expiresAt,
            );
            self::assertSame('withheld_expired', $completedExpired->status);
            self::assertNull($completedExpired->result_ref);
            self::assertSame('rights_expired_before_commit', $completedExpired->withheld_reason);

            // Attempt 2 starts while active, then rights are revoked mid-flight -> automatically withheld_revoked
            $attemptRevoked = $service->startProcessing([
                'operation_id' => '01920000-0000-7000-8000-000000000324',
                'source_id' => $source->id,
                'action' => 'model.inference',
                'purpose' => 'knowledge.publication',
                'region' => 'RU',
                'actor_id' => self::ACTOR,
                'started_at' => $now->addMinute(),
            ]);

            $updatedAttempts = [];
            KbMaterialProcessingAttempt::updated(static function (KbMaterialProcessingAttempt $attempt) use (&$updatedAttempts): void {
                $updatedAttempts[] = [$attempt->id, $attempt->status];
            });
            $service->revokeRightsRevision([
                'operation_id' => '01920000-0000-7000-8000-000000000325',
                'source_id' => $source->id,
                'rights_revision' => 1,
                'actor_id' => self::REVIEWER,
                'reason' => 'Mid-flight revocation',
                'revoked_at' => $now->addMinutes(2),
            ]);

            self::assertSame([[$attemptRevoked->id, 'withheld_revoked']], $updatedAttempts);

            $completedRevoked = $service->completeProcessing(
                operationId: $attemptRevoked->id,
                resultRef: 'vaulter:derivative:inference-output-2',
                completedAt: $now->addMinutes(3),
            );
            self::assertSame('withheld_revoked', $completedRevoked->status);
            self::assertNull($completedRevoked->result_ref);
            self::assertSame('rights_revision_revoked', $completedRevoked->withheld_reason);

            // Custody trigger forbids attaching a result_ref to a withheld attempt
            try {
                KbMaterialProcessingAttempt::query()
                    ->whereKey($completedRevoked->id)
                    ->update(['result_ref' => 'vaulter:leaked-output']);
                self::fail('Custody trigger must block disclosing result_ref on a withheld processing attempt.');
            } catch (QueryException) {
                self::assertNull($completedRevoked->fresh()->result_ref);
            }
        });
    }

    private function createApprovedSource(): KbSource
    {
        $source = KbSource::factory()->create([
            'source_type' => KbSourceType::ModernTextbook->value,
            'edition_kind' => KbEditionKind::Original->value,
            'license_basis' => 'Publisher contract basis',
            'created_by' => self::ACTOR,
        ]);

        app(SubmitForLegalReview::class)->execute($source->id, self::ACTOR);
        app(ApproveSource::class)->execute($source->id, self::REVIEWER, [
            'legal_reviewed_by' => 'Named native review fixture',
            'legal_reviewed_at' => now()->toIso8601String(),
            'legal_review_notes' => 'Approved for material expiry/revocation test',
        ]);

        return $source->fresh();
    }
}
