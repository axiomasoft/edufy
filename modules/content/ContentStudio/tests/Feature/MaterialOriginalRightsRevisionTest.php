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
use ContentStudio\Domain\Knowledge\Models\KbMaterialOriginal;
use ContentStudio\Domain\Knowledge\Models\KbMaterialRightsRevision;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Tests\Support\KbAuditReadFixture;
use ContentStudio\Tests\Support\KbComponentCapabilities;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use ContentStudio\Tests\Support\SyntheticAzguardMaterialRightsAuthority;
use ContentStudio\Tests\Support\SyntheticVaulterMaterialOriginalCustody;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

require_once __DIR__.'/../Support/KbOwnerFixture.php';
require_once __DIR__.'/../Support/SyntheticMaterialRightsFixtures.php';

use function ContentStudio\Tests\Support\publishKbOwnerEntry;

final class MaterialOriginalRightsRevisionTest extends ServiceTestCase
{
    use KbOwnerFixture;

    private const string ACTOR = '01920000-0000-7000-8000-0000000000b1';

    private const string REVIEWER = '01920000-0000-7000-8000-0000000000b2';

    private const string OTHER_ACTOR = '01920000-0000-7000-8000-0000000000b3';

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
    }

    protected function tearDown(): void
    {
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public function test_default_production_ports_fail_closed_and_refuse_ambient_sql_transactions(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $source = $this->createApprovedSource();
            $service = app(MaterialRightsLifecycleService::class);

            try {
                $service->bindOriginal([
                    'operation_id' => '01920000-0000-7000-8000-000000000101',
                    'source_id' => $source->id,
                    'expected_source_revision' => 1,
                    'file_version_id' => '01920000-0000-7000-8000-000000000201',
                    'version_number' => 1,
                    'sha256' => hash('sha256', 'original-pdf-v1'),
                    'size_bytes' => 4096,
                    'content_type' => 'application/pdf',
                    'actor_id' => self::ACTOR,
                ]);
                self::fail('Default VaulterMaterialOriginalCustody must fail closed.');
            } catch (CapabilityUnavailable $e) {
                self::assertSame('content.vaulter.material_original_custody', $e->operation);
            }

            try {
                DB::transaction(fn () => $service->bindOriginal([
                    'operation_id' => '01920000-0000-7000-8000-000000000102',
                    'source_id' => $source->id,
                    'expected_source_revision' => 1,
                    'file_version_id' => '01920000-0000-7000-8000-000000000201',
                    'version_number' => 1,
                    'sha256' => hash('sha256', 'original-pdf-v1'),
                    'size_bytes' => 4096,
                    'content_type' => 'application/pdf',
                    'actor_id' => self::ACTOR,
                ]));
                self::fail('Ambient SQL transaction must be rejected before external port call.');
            } catch (DomainException $e) {
                self::assertStringContainsString('ambient SQL transaction', $e->getMessage());
            }
        });
    }

    public function test_original_binding_enforces_byte_safety_custody_verification_idempotency_and_no_silent_overwrite(): void
    {
        $this->bindSyntheticWitnesses();

        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $source = $this->createApprovedSource();
            $service = app(MaterialRightsLifecycleService::class);
            $fileVersionId = '01920000-0000-7000-8000-000000000201';
            $shaV1 = hash('sha256', 'algebra-7-v1-bytes');

            $this->vaulterWitness->registerVersion(
                fileVersionId: $fileVersionId,
                versionNumber: 1,
                sha256: $shaV1,
                sizeBytes: 120_000,
                contentType: 'application/pdf',
            );

            // Reject retired Q05 scan_status
            try {
                $service->bindOriginal([
                    'operation_id' => '01920000-0000-7000-8000-000000000110',
                    'source_id' => $source->id,
                    'expected_source_revision' => 1,
                    'file_version_id' => $fileVersionId,
                    'version_number' => 1,
                    'sha256' => $shaV1,
                    'size_bytes' => 120_000,
                    'content_type' => 'application/pdf',
                    'actor_id' => self::ACTOR,
                    'scan_status' => 'clean',
                ]);
                self::fail('Retired Q05 scan_status must be rejected.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('scan_status', $e->getMessage());
            }

            // Reject oversized > 32 MiB
            try {
                $service->bindOriginal([
                    'operation_id' => '01920000-0000-7000-8000-000000000111',
                    'source_id' => $source->id,
                    'expected_source_revision' => 1,
                    'file_version_id' => $fileVersionId,
                    'version_number' => 1,
                    'sha256' => $shaV1,
                    'size_bytes' => MaterialRightsLifecycleService::MAX_ORIGINAL_BYTES + 1,
                    'content_type' => 'application/pdf',
                    'actor_id' => self::ACTOR,
                ]);
                self::fail('Oversized original must be rejected.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('32 MiB', $e->getMessage());
            }

            // Positive bind
            $cmdV1 = [
                'operation_id' => '01920000-0000-7000-8000-000000000112',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'file_version_id' => $fileVersionId,
                'version_number' => 1,
                'sha256' => $shaV1,
                'size_bytes' => 120_000,
                'content_type' => 'application/pdf',
                'actor_id' => self::ACTOR,
            ];
            $originalV1 = $service->bindOriginal($cmdV1);
            self::assertSame('active', $originalV1->status);
            self::assertSame(1, $originalV1->source_revision);
            self::assertSame(1, $this->vaulterWitness->calls);

            // Idempotent replay with same operation_id + payload returns same row without extra external call
            $replay = $service->bindOriginal($cmdV1);
            self::assertSame($originalV1->id, $replay->id);
            self::assertSame(1, $this->vaulterWitness->calls);

            // Conflicting replay with same operation_id but different actor or hash fails closed
            try {
                $service->bindOriginal([...$cmdV1, 'actor_id' => self::OTHER_ACTOR]);
                self::fail('Conflicting actor on same operation_id must fail.');
            } catch (DomainException $e) {
                self::assertStringContainsString('operation_id conflict', $e->getMessage());
            }

            // Silent byte replacement on same (file_version_id, version_number) is forbidden
            $shaTampered = hash('sha256', 'tampered-bytes');
            $this->vaulterWitness->registerVersion(
                fileVersionId: $fileVersionId,
                versionNumber: 1,
                sha256: $shaTampered,
                sizeBytes: 120_000,
                contentType: 'application/pdf',
            );
            try {
                $service->bindOriginal([
                    ...$cmdV1,
                    'operation_id' => '01920000-0000-7000-8000-000000000113',
                    'sha256' => $shaTampered,
                ]);
                self::fail('Silent byte replacement on version 1 must be rejected.');
            } catch (DomainException $e) {
                self::assertStringContainsString('Silent byte replacement', $e->getMessage());
            }
        });
    }

    public function test_rights_revision_chain_action_matrix_and_source_edition_revision_invalidation(): void
    {
        $this->bindSyntheticWitnesses();

        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            config(['cache.default' => 'array']);
            $source = $this->createApprovedSource();
            $service = app(MaterialRightsLifecycleService::class);

            $fileVersionId = '01920000-0000-7000-8000-000000000210';
            $shaV1 = hash('sha256', 'physics-8-v1');
            $this->vaulterWitness->registerVersion($fileVersionId, 1, $shaV1, 65_536, 'application/pdf');

            $originalV1 = $service->bindOriginal([
                'operation_id' => '01920000-0000-7000-8000-000000000120',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'file_version_id' => $fileVersionId,
                'version_number' => 1,
                'sha256' => $shaV1,
                'size_bytes' => 65_536,
                'content_type' => 'application/pdf',
                'actor_id' => self::ACTOR,
            ]);

            // Before rights revision is recorded, LegalPublicationGate and PublishEntry block entry for source with bound original
            try {
                publishKbOwnerEntry(['source_id' => $source->id, 'created_by' => self::ACTOR]);
                self::fail('PublishEntry must be blocked when source has bound original without active rights revision.');
            } catch (\LogicException $e) {
                self::assertStringContainsString('Guard', $e->getMessage());
            }

            $now = CarbonImmutable::now('UTC');
            $rev1Cmd = [
                'operation_id' => '01920000-0000-7000-8000-000000000121',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'original_id' => $originalV1->id,
                'expected_predecessor_revision' => null,
                'reviewer_id' => self::REVIEWER,
                'evidence_ref' => 'vaulter:contract-doc:2026-01',
                'rights_basis' => 'publisher_license',
                'basis_reference' => 'License #RU-2026-99',
                'processing_policy_ref' => 'azguard:policy:kb-processing',
                'processing_policy_revision' => '2026.1',
                'allowed_actions' => [
                    'acquisition.storage',
                    'ocr.extraction',
                    'model.inference',
                    'transformation.publication',
                    'lesson.read',
                ],
                'allowed_purposes' => ['knowledge.publication', 'curriculum.lesson'],
                'allowed_audiences' => ['student', 'teacher'],
                'age_min' => 10,
                'age_max' => 16,
                'allowed_regions' => ['RU'],
                'provider_residency_constraints' => ['RU'],
                'cross_border_allowed' => false,
                'effective_from' => $now->subHour(),
                'expires_at' => $now->addMonths(6),
            ];

            $rev1 = $service->recordRightsRevision($rev1Cmd);
            self::assertSame(1, $rev1->rights_revision);
            self::assertNull($rev1->predecessor_id);
            self::assertSame('active', $rev1->status);
            self::assertContains('model.training', $rev1->denied_actions);
            self::assertContains('provider.transfer', $rev1->denied_actions);

            // Idempotent replay returns identical revision
            $rev1Replay = $service->recordRightsRevision($rev1Cmd);
            self::assertSame($rev1->id, $rev1Replay->id);

            // LegalPublicationGate, PublishEntry, and KbResolverPort now allow the entry
            $entry = publishKbOwnerEntry(['source_id' => $source->id, 'created_by' => self::ACTOR]);
            self::assertTrue(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            $resolver = app(KbResolverPort::class);
            $context = new KbContext(scopeIds: [], studentAge: 12);
            self::assertSame($entry->id, $resolver->resolve($entry->topic_id, $context)->entries[0]->entryId);

            // Evaluate action matrix: allowed vs default-denied model.training / cross-border / region / age
            self::assertTrue($service->evaluateProcessing($source->id, 'ocr.extraction', [
                'purpose' => 'knowledge.publication',
                'region' => 'RU',
                'audience' => 'student',
                'student_age' => 12,
                'expected_original_sha256' => $shaV1,
                'at' => $now,
            ])->allowed);

            self::assertSame(
                'action_not_permitted',
                $service->evaluateProcessing($source->id, 'model.training', [
                    'purpose' => 'knowledge.publication',
                    'region' => 'RU',
                    'at' => $now,
                ])->reason,
            );

            self::assertSame(
                'cross_border_not_permitted',
                $service->evaluateProcessing($source->id, 'model.inference', [
                    'purpose' => 'knowledge.publication',
                    'region' => 'RU',
                    'is_cross_border' => true,
                    'at' => $now,
                ])->reason,
            );

            self::assertSame(
                'age_out_of_bounds',
                $service->evaluateProcessing($source->id, 'lesson.read', [
                    'purpose' => 'curriculum.lesson',
                    'region' => 'RU',
                    'student_age' => 8,
                    'at' => $now,
                ])->reason,
            );

            // Conflicting concurrent rights revision with stale predecessor (null instead of 1) fails closed
            try {
                $service->recordRightsRevision([
                    ...$rev1Cmd,
                    'operation_id' => '01920000-0000-7000-8000-000000000122',
                    'expected_predecessor_revision' => null,
                    'basis_reference' => 'Conflicting License #2',
                ]);
                self::fail('Stale predecessor revision must be rejected.');
            } catch (DomainException $e) {
                self::assertStringContainsString('predecessor mismatch', $e->getMessage());
            }

            // Record revision 2 superseding revision 1
            $rev2 = $service->recordRightsRevision([
                ...$rev1Cmd,
                'operation_id' => '01920000-0000-7000-8000-000000000123',
                'expected_predecessor_revision' => 1,
                'basis_reference' => 'Amended License #RU-2026-100',
            ]);
            self::assertSame(2, $rev2->rights_revision);
            self::assertSame($rev1->id, $rev2->predecessor_id);
            $rev1->refresh();
            self::assertSame('superseded', $rev1->status);
            self::assertSame($rev2->id, $rev1->superseded_by_id);

            // Edition change on KbSource advances source_revision (1 -> 2) via trigger and invalidates rev2
            $updatedSource = $service->updateSourceEdition($source->id, [
                'edition_kind' => KbEditionKind::RevisedEdition->value,
                'publisher' => 'Updated Prosveshchenie Edition',
            ], self::ACTOR);
            self::assertSame(2, $updatedSource->source_revision);

            self::assertSame(
                'original_missing_or_stale',
                $service->evaluateProcessing($source->id, 'transformation.publication', ['at' => $now])->reason,
            );
            self::assertFalse(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            self::assertSame([], $resolver->resolve($entry->topic_id, $context)->entries);
        });
    }

    public function test_database_custody_triggers_prevent_deleting_or_mutating_immutable_original_and_rights_fields(): void
    {
        $this->bindSyntheticWitnesses();

        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $source = $this->createApprovedSource();
            $service = app(MaterialRightsLifecycleService::class);
            $fileVersionId = '01920000-0000-7000-8000-000000000220';
            $sha = hash('sha256', 'immutable-custody-bytes');
            $this->vaulterWitness->registerVersion($fileVersionId, 1, $sha, 8192, 'application/pdf');

            $original = $service->bindOriginal([
                'operation_id' => '01920000-0000-7000-8000-000000000130',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'file_version_id' => $fileVersionId,
                'version_number' => 1,
                'sha256' => $sha,
                'size_bytes' => 8192,
                'content_type' => 'application/pdf',
                'actor_id' => self::ACTOR,
            ]);

            $now = CarbonImmutable::now('UTC');
            $rights = $service->recordRightsRevision([
                'operation_id' => '01920000-0000-7000-8000-000000000131',
                'source_id' => $source->id,
                'expected_source_revision' => 1,
                'original_id' => $original->id,
                'expected_predecessor_revision' => null,
                'reviewer_id' => self::REVIEWER,
                'evidence_ref' => 'vaulter:contract-doc:2026-02',
                'rights_basis' => 'publisher_license',
                'basis_reference' => 'License #RU-2026-101',
                'processing_policy_ref' => 'azguard:policy:kb-processing',
                'processing_policy_revision' => '2026.1',
                'allowed_actions' => ['acquisition.storage', 'transformation.publication'],
                'allowed_purposes' => ['knowledge.publication'],
                'allowed_audiences' => ['student'],
                'age_min' => 10,
                'age_max' => 16,
                'allowed_regions' => ['RU'],
                'effective_from' => $now->subHour(),
                'expires_at' => $now->addDay(),
            ]);

            try {
                KbMaterialOriginal::query()->whereKey($original->id)->update(['sha256' => str_repeat('f', 64)]);
                self::fail('Mutating original sha256 must be blocked by custody trigger.');
            } catch (QueryException) {
                self::assertSame($sha, $original->fresh()->sha256);
            }

            try {
                KbMaterialRightsRevision::query()->whereKey($rights->id)->update(['rights_basis' => 'public_domain']);
                self::fail('Mutating rights_basis must be blocked by custody trigger.');
            } catch (QueryException) {
                self::assertSame('publisher_license', $rights->fresh()->rights_basis);
            }

            try {
                KbMaterialRightsRevision::query()->whereKey($rights->id)->delete();
                self::fail('Deleting rights revision row must be blocked by custody trigger.');
            } catch (QueryException) {
                self::assertNotNull($rights->fresh());
            }
        });
    }

    private function bindSyntheticWitnesses(): void
    {
        $this->app->instance(MaterialOriginalCustodyPort::class, $this->vaulterWitness);
        $this->app->instance(MaterialRightsAuthorityPort::class, $this->azguardWitness);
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
            'legal_review_notes' => 'Approved for material original/rights revision test',
        ]);

        return $source->fresh();
    }
}
