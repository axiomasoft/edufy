<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\ChatTranscript\ContentVisibility;
use ContentStudio\Application\ChatTranscript\HumanAudience;
use ContentStudio\Application\Knowledge\Publication\WithdrawKbRevision;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Providers\ContentTranscriptServiceProvider;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use ContentStudio\Tests\Support\MaterialAudienceFixture;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\TransportPublicationFixture;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function ContentStudio\Tests\Support\publishKbOwnerEntry;

require_once __DIR__.'/../Support/KbOwnerFixture.php';
require_once __DIR__.'/../Support/MaterialAudienceFixture.php';
require_once dirname(__DIR__, 5).'/tools/testing/TransportPublicationFixture.php';

/** Actual Content runtime LOGIN, publication/withdrawal and wire handler; other owner replies are named fixtures. */
final class KbPassageWireTest extends ServiceTestCase
{
    use KbOwnerFixture;

    private const BEARER = 'material-read-ai-test-000000000000000001';

    private MaterialAudienceFixture $facts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectKbOwner();
        OwnerRuntimeFixture::resetTransport('moderation');
        $this->enableKbComponentCapabilities();
        $catalog = new ContractCatalog(dirname(__DIR__, 5).'/contracts');
        $this->app->instance(ContractCatalog::class, $catalog);
        $this->facts = new MaterialAudienceFixture($catalog);
        $this->app->instance(HumanAudience::class, $this->facts->audience());
        $this->app->instance(PublicationPrescreen::class, new KbPrescreenFixture);
        config()->set('content.material.enabled', true);
        config()->set('content.transcript.enabled', true);
        config()->set('content.wire.credentials', [
            ['caller' => 'ai', 'sha256' => hash('sha256', self::BEARER), 'testing' => true,
                'operations' => ['content.passages.read']],
            ['caller' => 'community', 'sha256' => hash('sha256', self::BEARER.'other'), 'testing' => true,
                'operations' => ['content.passages.read']],
        ]);
    }

    protected function tearDown(): void
    {
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public function test_configured_http_route_uses_the_owner_handler(): void
    {
        $this->app->getProvider(ContentTranscriptServiceProvider::class)->boot();
        $entry = $this->published();

        $this->postJson('/internal/v1/passages/read', $this->envelope($entry), ['Authorization' => 'Bearer '.self::BEARER])
            ->assertOk()->assertJsonPath('data.result.status', 'available')
            ->assertJsonPath('data.result.passage.entry_id', $entry->id)
            ->assertJsonPath('data.result.passage.text', 'Разрешённый текст 🌍');
    }

    public function test_available_passage_has_current_provenance_and_never_returns_private_or_unbounded_sections(): void
    {
        $entry = $this->published();
        self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $reply = $this->read($entry);
        self::assertSame(200, $reply->status);
        $result = $reply->body['data']->result;
        self::assertSame('available', $result['status']);
        self::assertSame('Разрешённый текст 🌍', $result['passage']['text']);
        self::assertSame($entry->published_basis_id, $result['passage']['publication_basis_id']);
        self::assertSame($entry->material_revision, $result['passage']['material_revision']);
        self::assertSame($entry->topic_id, $result['passage']['topic_id']);
        self::assertSame(1, $result['passage']['section_index']);
        self::assertSame('sha-256:'.hash('sha256', $result['passage']['text']), $result['passage']['section_hash']);
        self::assertSame(MaterialAudienceFixture::ACTOR, $result['passage']['rights']['actor_id']);
        self::assertStringNotContainsString('ANSWER-KEY', json_encode($reply->body, JSON_THROW_ON_ERROR));
        foreach ([0 => 'denied', 2 => 'empty', 3 => 'denied', 4 => 'denied'] as $section => $status) {
            self::assertSame(['status' => $status, 'passage' => null], $this->read($entry, ['section_index' => $section])->body['data']->result);
        }
        foreach ($this->facts->requests as $request) {
            if ($request['operation'] === 'identity.principals.validate') {
                self::assertSame('ai', $request['payload']['audience']);
                self::assertTrue($request['actor_proof_present']);
            } else {
                self::assertFalse($request['actor_proof_present']);
            }
        }
    }

    public function test_bearer_purpose_principal_enrollment_class_age_and_school_do_not_grant_each_other(): void
    {
        $entry = $this->published();
        self::assertSame(401, $this->read($entry, bearer: 'wrong')->status);
        self::assertSame(403, $this->read($entry, bearer: self::BEARER.'other')->status);
        self::assertSame(422, $this->read($entry, ['purpose' => 'transcript.export'])->status);
        self::assertSame(422, $this->read($entry, credential: null)->status);
        self::assertSame([], $this->facts->requests);
        self::assertSame(403, $this->read($entry, ['actor_id' => (string) Str::uuid7()])->status);
        self::assertSame([], $this->facts->requests);
        self::assertSame(403, $this->read($entry, ['class_id' => (string) Str::uuid7()])->status);
        self::assertSame(403, $this->read($entry, school: (string) Str::uuid7())->status);
        $this->facts->enrolled = false;
        self::assertSame(403, $this->read($entry)->status);
        $this->facts->enrolled = true;
        $this->facts->student = false;
        self::assertSame(403, $this->read($entry)->status);
        $this->facts->student = true;
        $this->facts->age = 30;
        self::assertSame(['status' => 'denied', 'passage' => null], $this->read($entry)->body['data']->result);
        $this->facts->age = 12;
        $this->facts->expires = (new DateTimeImmutable('-1 minute'))->format(DATE_ATOM);
        self::assertSame(403, $this->read($entry)->status);
    }

    public function test_missing_unpublished_stale_and_withdrawn_are_distinct_without_positive_authority_cache(): void
    {
        $entry = $this->published();
        self::assertSame('available', $this->read($entry)->body['data']->result['status']);
        self::assertSame(['status' => 'missing', 'passage' => null], $this->read($entry, ['entry_id' => (string) Str::uuid7()])->body['data']->result);
        self::assertSame(['status' => 'stale', 'passage' => null], $this->read($entry, ['requested_revision' => $entry->material_revision + 1])->body['data']->result);
        $draft = KbEntry::factory()->create(['created_by' => MaterialAudienceFixture::ACTOR])->refresh();
        self::assertSame(['status' => 'unpublished', 'passage' => null], $this->read($draft)->body['data']->result);
        $this->withdraw($entry);
        self::assertSame(['status' => 'withdrawn', 'passage' => null], $this->read($entry)->body['data']->result);
    }

    public function test_inheritance_and_foreign_school_references_cannot_bypass_owner_selection(): void
    {
        $base = $this->published(['mode' => KbEntryMode::Override]);
        $override = $this->published(['topic_id' => $base->topic_id, 'scope_type' => 'org_schools',
            'scope_id' => MaterialAudienceFixture::SCHOOL, 'mode' => KbEntryMode::Override]);
        self::assertSame(['status' => 'denied', 'passage' => null], $this->read($base)->body['data']->result);
        self::assertSame('available', $this->read($override)->body['data']->result['status']);
        $additive = $this->published(['topic_id' => $base->topic_id, 'age_min' => null, 'age_max' => null]);
        self::assertSame('available', $this->read($additive)->body['data']->result['status']);
        $foreign = $this->published(['scope_type' => 'org_schools', 'scope_id' => (string) Str::uuid7()]);
        self::assertSame(['status' => 'denied', 'passage' => null], $this->read($foreign)->body['data']->result);
        self::assertSame(['status' => 'denied', 'passage' => null], $this->read($override, ['topic_id' => (string) Str::uuid7()])->body['data']->result);
    }

    public function test_principal_rotation_and_withdrawal_during_owner_reads_never_disclose_text(): void
    {
        $entry = $this->published();
        $validations = 0;
        $this->facts->onCall = function (string $op) use (&$validations): void {
            if ($op === 'identity.principals.validate' && ++$validations === 2) {
                $this->facts->principalRevision++;
            }
        };
        self::assertSame(['status' => 'denied', 'passage' => null], $this->read($entry)->body['data']->result);
        $validations = 0;
        $this->facts->onCall = function (string $op) use (&$validations, $entry): void {
            if ($op === 'identity.principals.validate' && ++$validations === 2) {
                $this->withdraw($entry);
            }
        };
        self::assertSame(['status' => 'withdrawn', 'passage' => null], $this->read($entry)->body['data']->result);
    }

    public function test_current_source_legal_reopening_blocks_previously_published_material(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $source = KbSource::factory()->create(['created_by' => MaterialAudienceFixture::ACTOR,
                'source_type' => KbSourceType::ModernTextbook, 'legal_status' => KbLegalStatus::LegalReviewPending]);
            $machines = app(StateMachinePort::class);
            $machines->fire('kb_source.approve', 'kb_source', $source->id, MaterialAudienceFixture::ACTOR, [
                'legal_reviewed_by' => MaterialAudienceFixture::ACTOR, 'legal_reviewed_at' => now()->toIso8601String(),
                'legal_review_notes' => 'Synthetic owner approval fixture', 'license_basis' => 'synthetic-test-license',
            ]);
            self::assertSame(KbLegalStatus::Approved, $source->fresh()->legal_status);
            $entry = $this->published(['source_id' => $source->id]);
            self::assertSame('available', $this->read($entry)->body['data']->result['status']);
            $machines->fire('kb_source.reopen', 'kb_source', $source->id, MaterialAudienceFixture::ACTOR);
            self::assertSame(KbLegalStatus::LegalReviewPending, $source->fresh()->legal_status);
            self::assertSame(['status' => 'denied', 'passage' => null], $this->read($entry)->body['data']->result);
            self::assertSame($entry->published_basis_id, $entry->fresh()->published_basis_id);
        });
    }

    public function test_outage_disabled_configuration_and_sql_transaction_never_become_missing_material(): void
    {
        $entry = $this->published();
        $this->facts->failure = 'unavailable';
        self::assertSame(503, $this->read($entry)->status);
        $this->facts->failure = 'forbidden';
        self::assertSame(403, $this->read($entry)->status);
        $this->facts->failure = null;
        config()->set('content.material.enabled', false);
        self::assertSame(403, $this->read($entry)->status);
        config()->set('content.material.enabled', true);
        $calls = count($this->facts->requests);
        DB::beginTransaction();
        try {
            self::assertSame(403, $this->read($entry)->status);
        } finally {
            DB::rollBack();
        }
        self::assertCount($calls, $this->facts->requests);
    }

    public function test_existing_transcript_read_keeps_its_community_audience_and_display_policy(): void
    {
        $entry = $this->published();
        app(TenantContext::class)->runFor(new TenantKey('school', MaterialAudienceFixture::SCHOOL), function () use ($entry): void {
            $visibility = app(ContentVisibility::class);
            $export = $visibility->read(MaterialAudienceFixture::ACTOR, MaterialAudienceFixture::ACTOR,
                MaterialAudienceFixture::CLASS_ID, $entry->id, 1, $entry->material_revision, 'transcript.export', 'actor-proof');
            self::assertTrue($export['visible']);
            self::assertSame('Разрешённый текст 🌍', $export['passage']);
            $display = $visibility->read(MaterialAudienceFixture::ACTOR, MaterialAudienceFixture::ACTOR,
                MaterialAudienceFixture::CLASS_ID, $entry->id, 1, $entry->material_revision, 'transcript.display', 'actor-proof');
            self::assertTrue($display['visible']);
            self::assertNull($display['passage']);
        });
        foreach ($this->facts->requests as $request) {
            if ($request['operation'] === 'identity.principals.validate') {
                self::assertSame('community', $request['payload']['audience']);
            }
        }
    }

    private function published(array $attributes = []): KbEntry
    {
        return publishKbOwnerEntry(['created_by' => MaterialAudienceFixture::ACTOR, 'age_min' => 7, 'age_max' => 17,
            'content' => ['schema_version' => 1, 'sections' => [
                ['kind' => 'teacher_only', 'body' => 'ANSWER-KEY'],
                ['kind' => 'student_safe', 'body' => 'Разрешённый текст 🌍'],
                ['kind' => 'student_safe', 'body' => '   '],
                ['kind' => 'unknown', 'body' => 'Not classified'],
                ['kind' => 'student_safe', 'body' => str_repeat('x', 4097)],
            ]], ...$attributes]);
    }

    private function read(KbEntry $entry, array $changes = [], ?string $credential = 'actor-proof',
        string $bearer = self::BEARER, string $school = MaterialAudienceFixture::SCHOOL): WireResponse
    {
        return app(WireKernel::class)->handle('POST', '/internal/v1/passages/read',
            ['authorization' => 'Bearer '.$bearer], json_encode($this->envelope($entry, $changes, $credential, $school), JSON_THROW_ON_ERROR));
    }

    private function envelope(KbEntry $entry, array $changes = [], ?string $credential = 'actor-proof',
        string $school = MaterialAudienceFixture::SCHOOL): array
    {
        return ['operation_id' => CallContext::uuid(), 'correlation_id' => CallContext::uuid(), 'causation_id' => null,
            'actor_credential' => $credential, 'scope' => ['type' => 'school', 'owner' => 'content', 'id' => $school,
                'purpose' => 'passages.read'], 'reason' => null, 'payload' => [
                    'actor_id' => MaterialAudienceFixture::ACTOR, 'learner_id' => MaterialAudienceFixture::ACTOR,
                    'class_id' => MaterialAudienceFixture::CLASS_ID, 'topic_id' => $entry->topic_id, 'entry_id' => $entry->id,
                    'section_index' => 1, 'requested_revision' => $entry->material_revision, 'purpose' => 'lesson.read', ...$changes,
                ]];
    }

    private function withdraw(KbEntry $entry): void
    {
        app(TenantContext::class)->runFor($entry->scope_type === null ? TenantKey::platform()
            : new TenantKey('school', $entry->scope_id), function () use ($entry): void {
                $basis = KbPublicationBasis::query()->findOrFail($entry->published_basis_id);
                $event = new EventEnvelopeData((string) Str::uuid7(), 'moderation.verdict.revoked', 1, new DateTimeImmutable,
                    $basis->school_id, ['type' => 'system', 'id' => null], ['verdict_id' => $basis->verdict_id, 'owner' => 'content',
                        'object_revision' => $basis->object_revision, 'school_id' => $basis->school_id]);
                TransportPublicationFixture::publish($event, 'moderation', WithdrawKbRevision::CONSUMER);
                self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            });
    }
}
