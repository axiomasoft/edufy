<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\Knowledge\Legal\ApproveSource;
use ContentStudio\Application\Knowledge\Legal\RejectSource;
use ContentStudio\Application\Knowledge\Legal\ReopenSource;
use ContentStudio\Application\Knowledge\Legal\SubmitForLegalReview;
use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Tests\Support\KbAuditReadFixture;
use ContentStudio\Tests\Support\KbComponentCapabilities;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__.'/../Support/KbOwnerFixture.php';

use function ContentStudio\Tests\Support\publishKbOwnerEntry;

/** Native source FSM and publication on actual content_runtime; no legal-review HTTP ingress is claimed. */
final class KbSourceRightsLifecycleTest extends ServiceTestCase
{
    use KbOwnerFixture;

    private const ACTOR = '01920000-0000-7000-8000-0000000000b1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectKbOwner();
        $this->enableKbComponentCapabilities(KbComponentCapabilities::SOURCE_LEGAL_IDS);
        $this->app->instance(PublicationPrescreen::class, new KbPrescreenFixture);
    }

    protected function tearDown(): void
    {
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public static function protectedTypes(): array
    {
        return [['soviet_textbook'], ['modern_textbook'], ['hybrid']];
    }

    #[DataProvider('protectedTypes')]
    public function test_native_reapproval_preserves_omitted_basis_and_rejects_clearing_last_basis(string $type): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($type): void {
            self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
            $source = KbSource::factory()->create(['source_type' => $type, 'created_by' => self::ACTOR]);
            app(SubmitForLegalReview::class)->execute($source->id, self::ACTOR);
            app(ApproveSource::class)->execute($source->id, self::ACTOR, $this->review() + ['license_basis' => 'Retained owner license']);
            $entry = KbEntry::factory()->create(['source_id' => $source->id, 'created_by' => self::ACTOR]);
            self::assertTrue(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            app(ReopenSource::class)->execute($source->id, self::ACTOR);
            self::assertFalse(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            app(ApproveSource::class)->execute($source->id, self::ACTOR, $this->review());
            self::assertSame('Retained owner license', $source->fresh()->license_basis);
            self::assertTrue(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            app(ReopenSource::class)->execute($source->id, self::ACTOR);
            $before = $source->fresh()->getRawOriginal();
            $audit = KbAuditReadFixture::query()->count();
            $outbox = DB::table('carrier_outbox')->count();
            try {
                app(ApproveSource::class)->execute($source->id, self::ACTOR, $this->review() + ['license_basis' => null]);
                self::fail('Clearing the last basis must refuse approval.');
            } catch (LogicException $error) {
                self::assertStringContainsString('Policy', $error->getMessage());
            }
            self::assertSame($before, $source->fresh()->getRawOriginal());
            self::assertSame($audit + 1, KbAuditReadFixture::query()->count());
            self::assertSame(1, KbAuditReadFixture::query()->where('action', 'kb_source.approve.denied')->where('object_id', $source->id)->count());
            self::assertSame($outbox, DB::table('carrier_outbox')->count());
            app(ApproveSource::class)->execute($source->id, self::ACTOR,
                $this->review() + ['license_basis' => null, 'public_domain_basis' => 'Replacement owner basis']);
            self::assertNull($source->fresh()->license_basis);
            self::assertSame('Replacement owner basis', $source->fresh()->public_domain_basis);
            self::assertTrue(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
        });
    }

    public function test_methodology_review_and_rejection_stop_publication_until_owner_approval(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $source = KbSource::factory()->create(['created_by' => self::ACTOR]);
            $entry = KbEntry::factory()->create(['source_id' => $source->id, 'created_by' => self::ACTOR]);
            self::assertTrue(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            app(SubmitForLegalReview::class)->execute($source->id, self::ACTOR);
            self::assertFalse(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            app(RejectSource::class)->execute($source->id, self::ACTOR, $this->review());
            self::assertFalse(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared);
            app(SubmitEntry::class)->execute($entry->id, self::ACTOR);
            try {
                app(PublishEntry::class)->execute($entry->id, self::ACTOR,
                    ['moderated_by' => self::ACTOR, 'moderated_at' => now()->toIso8601String()]);
                self::fail('Rejected source must not publish.');
            } catch (LogicException $error) {
                self::assertStringContainsString('Guard', $error->getMessage());
            }
            self::assertNull($entry->fresh()->published_basis_id);
            app(ReopenSource::class)->execute($source->id, self::ACTOR);
            app(ApproveSource::class)->execute($source->id, self::ACTOR, $this->review());
            self::assertSame(KbLegalStatus::Approved, $source->fresh()->legal_status);
            app(PublishEntry::class)->execute($entry->id, self::ACTOR,
                ['moderated_by' => self::ACTOR, 'moderated_at' => now()->toIso8601String()]);
            self::assertNotNull($entry->fresh()->published_basis_id);
        });
    }

    public function test_legacy_approved_protected_row_without_basis_cannot_grant_material_rights(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            // Explicit legacy corruption fixture, not an approval producer or a public exploit.
            $source = KbSource::factory()->create(['source_type' => 'modern_textbook',
                'legal_status' => 'approved', 'created_by' => self::ACTOR]);
            $entry = KbEntry::factory()->create(['source_id' => $source->id, 'created_by' => self::ACTOR]);
            $verdict = app(LegalPublicationGate::class)->isCleared($entry->id);
            self::assertFalse($verdict->cleared);
            self::assertSame('legal_rights_basis_missing', $verdict->reason);
        });
    }

    public function test_local_resolver_rechecks_source_review_even_when_a_positive_resolution_was_cached(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            config(['cache.default' => 'array']);
            $source = KbSource::factory()->create(['created_by' => self::ACTOR]);
            $entry = publishKbOwnerEntry(['source_id' => $source->id, 'created_by' => self::ACTOR]);
            $resolver = app(KbResolverPort::class);
            $context = new KbContext(scopeIds: [], studentAge: 12);
            self::assertSame($entry->id, $resolver->resolve($entry->topic_id, $context)->entries[0]->entryId);
            app(SubmitForLegalReview::class)->execute($source->id, self::ACTOR);
            self::assertSame([], $resolver->resolve($entry->topic_id, $context)->entries);
            app(RejectSource::class)->execute($source->id, self::ACTOR, $this->review());
            self::assertSame([], $resolver->resolve($entry->topic_id, $context)->entries);
            app(ReopenSource::class)->execute($source->id, self::ACTOR);
            self::assertSame([], $resolver->resolve($entry->topic_id, $context)->entries);
            app(ApproveSource::class)->execute($source->id, self::ACTOR, $this->review());
            self::assertSame($entry->id, $resolver->resolve($entry->topic_id, $context)->entries[0]->entryId);
        });
    }

    public function test_content_runtime_cannot_adopt_files_sql_or_k2_authority(): void
    {
        self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $function = DB::selectOne("SELECT pg_get_userbyid(p.proowner) AS owner,
            has_function_privilege(current_user, p.oid, 'EXECUTE') AS allowed
            FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = 'files' AND p.proname = 'commit_binding_v1'");
        self::assertSame('files_k2', $function->owner);
        self::assertFalse($function->allowed);
        try {
            DB::select('SELECT files.commit_binding_v1(?::uuid, 1)', ['01920000-0000-7000-8000-000000000001']);
            self::fail('Content must not gain native file binding.');
        } catch (QueryException $error) {
            self::assertSame('42501', $error->errorInfo[0]);
        }
    }

    private function review(): array
    {
        return ['legal_reviewed_by' => 'Named native review fixture', 'legal_reviewed_at' => now()->toIso8601String(),
            'legal_review_notes' => 'Current source review fixture; not production legal ingress'];
    }
}
