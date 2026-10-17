<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature;

use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Profile\UpdateKnowledgeMap;
use AiCore\Contracts\KnowledgeMapEntryData;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Contracts\PersonalArtifactWriter;
use AiCore\Contracts\TopicRef;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use AiCore\Infrastructure\Unavailable\ContentTopicResolutionUnavailable;
use AiCore\Infrastructure\Unavailable\IdentityConsentService;
use AiCore\Infrastructure\Unavailable\PlatformErasureReviewSource;
use AiCore\Tests\Support\InteractiveWorld;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Consumer successors only: actual Content lookup and foreign deletion remain OPEN in the frozen original. */
final class NativeKnowledgeMapMaterialBindingTest extends ServiceTestCase
{
    use CommittedDatabase;

    private string $student = '01920000-0000-7000-8000-0000000000b1';

    private string $parent = '01920000-0000-7000-8000-0000000000b2';

    private string $discipline;

    private string $school;

    private InteractiveWorld $facts;

    private TopicRef $catalogTopic;

    private TopicResolutionPort $productionTopics;

    private array $topicReads = [];

    private array $consentReads = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->productionTopics = app(TopicResolutionPort::class);
        $this->facts = InteractiveWorld::bind();
        $this->catalogTopic = $this->facts->topic('homework-fractions');
        $this->discipline = (string) Str::uuid7();
        $this->school = (string) Str::uuid7();
        $this->current(null, true);
        $this->current($this->school, true);

        // Named owner facts only. Every foreign read must precede the real AI transaction/lock.
        $topics = \Mockery::mock(TopicResolutionPort::class);
        $topics->shouldReceive('resolveByKey')->andReturnUsing(function (string $topicKey): ?TopicRef {
            self::assertSame(0, DB::transactionLevel());
            $this->topicReads[] = [$topicKey, app(TenantContext::class)->key()->storedId()];

            return $this->facts->resolveByKey($topicKey);
        });
        app()->instance(TopicResolutionPort::class, $topics);
        $consents = \Mockery::mock(ConsentService::class);
        $consents->shouldReceive('current')->andReturnUsing(function (string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame($schoolId, app(TenantContext::class)->key()->storedId());
            $this->consentReads[] = [$studentId, $type, $scope, $schoolId];

            return $this->facts->current($studentId, $type, $scope, $schoolId);
        });
        app()->instance(ConsentService::class, $consents);
        $erasure = \Mockery::mock(ErasureReviewSource::class);
        $erasure->shouldReceive('requests')->andReturnUsing(function (string $studentId): array {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame($this->student, $studentId);

            return []; // Answered no request; not a production Platform authority claim.
        });
        app()->instance(ErasureReviewSource::class, $erasure);
        OwnerRuntimeFixture::connect();
        self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
        self::assertSame(0, DB::transactionLevel());
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        OwnerRuntimeFixture::restore();
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    public function test_production_topic_port_refuses_lookup_and_binding_without_writing(): void
    {
        self::assertInstanceOf(ContentTopicResolutionUnavailable::class, $this->productionTopics);
        $this->scope(null, function (): void {
            $this->unavailable(fn () => $this->productionTopics->resolveByKey('homework-fractions'), 'ai.content.topic_resolution.resolve_by_key');
            $this->unavailable(fn () => $this->productionTopics->resolveById($this->catalogTopic->id), 'ai.content.topic_resolution.resolve_by_id');
            $profile = new UpdateKnowledgeMap(topics: $this->productionTopics);
            $this->unavailable(fn () => $profile->applyRunResult($this->student, $this->discipline, $this->delta()), 'ai.content.topic_resolution.resolve_by_key');
            self::assertSame(0, KnowledgeMapEntry::query()->count());
            self::assertSame([], $this->consentReads);
        });
    }

    public function test_resolves_named_catalog_topic_fact_by_key(): void
    {
        $this->scope(null, function (): void {
            $ref = app(TopicResolutionPort::class)->resolveByKey(topicKey: 'homework-fractions');
            self::assertNotNull($ref);
            self::assertSame($this->catalogTopic->id, $ref->id);
            self::assertSame('homework-fractions', $ref->topicKey);
            self::assertSame([['homework-fractions', null]], $this->topicReads);
            self::assertSame(0, KnowledgeMapEntry::query()->count());
        });
    }

    public function test_binds_catalog_reference_on_real_platform_and_school_rows_and_updates(): void
    {
        foreach ([null, $this->school] as $school) {
            $this->scope($school, function () use ($school): void {
                $entry = $this->write();
                self::assertSame($this->catalogTopic->id, $entry->kbTopicId);
                $row = KnowledgeMapEntry::query()->findOrFail($entry->id);
                self::assertSame($this->catalogTopic->id, $row->kb_topic_id);
                self::assertSame($school, $row->source_school_id);
                self::assertSame($this->student, $row->student_id);
                self::assertSame($this->discipline, $row->discipline_id);
                self::assertSame(0.5, $row->mastery);
                $updated = $this->write();
                self::assertSame($entry->id, $updated->id);
                self::assertSame($this->catalogTopic->id, $updated->kbTopicId);
                self::assertSame(2, $row->refresh()->sessions_count);
                self::assertSame($school, app(TenantContext::class)->key()->storedId());
            });
        }
        self::assertSame([
            [$this->student, 'ai_behavior_analysis', ConsentScope::Platform, null],
            [$this->student, 'ai_behavior_analysis', ConsentScope::Platform, null],
            [$this->student, 'ai_behavior_analysis', ConsentScope::School, $this->school],
            [$this->student, 'ai_behavior_analysis', ConsentScope::Platform, null],
            [$this->student, 'ai_behavior_analysis', ConsentScope::School, $this->school],
            [$this->student, 'ai_behavior_analysis', ConsentScope::Platform, null],
        ], $this->consentReads);
        self::assertSame([['homework-fractions', null], ['homework-fractions', null], ['homework-fractions', $this->school], ['homework-fractions', $this->school]], $this->topicReads);
        $this->scope(null, fn () => self::assertSame(2, KnowledgeMapEntry::query()->where('student_id', $this->student)->count()));
    }

    public function test_answered_unknown_topic_creates_an_unbound_ai_row(): void
    {
        $this->scope(null, function (): void {
            $entry = $this->write('missing-topic');
            self::assertNull($entry->kbTopicId);
            self::assertNull(KnowledgeMapEntry::query()->findOrFail($entry->id)->kb_topic_id);
            self::assertSame([['missing-topic', null]], $this->topicReads);
            self::assertCount(1, $this->consentReads);
            self::assertSame(1, KnowledgeMapEntry::query()->count());
        });
    }

    public function test_current_school_and_platform_denial_preserves_existing_binding_and_blocks_new_rows(): void
    {
        $this->scope($this->school, function (): void {
            $entry = $this->write();
            $before = KnowledgeMapEntry::query()->findOrFail($entry->id)->getRawOriginal();
            $this->current($this->school, false);
            $this->denied(fn () => $this->write());
            $this->denied(fn () => $this->write(topic: 'denied-new'));
            $this->current($this->school, true);
            $prepared = app(UpdateKnowledgeMap::class)->prepare($this->student, $this->discipline, $this->delta());
            $this->current(null, false);
            $this->denied(fn () => app(UpdateKnowledgeMap::class)->applyPrepared($prepared));
            self::assertSame($before, KnowledgeMapEntry::query()->findOrFail($entry->id)->getRawOriginal());
            self::assertSame(1, KnowledgeMapEntry::query()->count());
            self::assertSame($this->school, app(TenantContext::class)->key()->storedId());
            $this->current(null, true);
            self::assertSame($entry->id, $this->write()->id);
        });
    }

    public function test_unavailable_topic_or_consent_never_becomes_an_unknown_answer_or_a_write(): void
    {
        $this->scope(null, function (): void {
            $entry = $this->write();
            $before = KnowledgeMapEntry::query()->findOrFail($entry->id)->getRawOriginal();
            $profile = new UpdateKnowledgeMap(topics: $this->productionTopics);
            foreach (['fractions', 'outage-new'] as $topic) {
                $this->unavailable(fn () => $profile->applyRunResult($this->student, $this->discipline, $this->delta(topic: $topic)), 'ai.content.topic_resolution.resolve_by_key');
            }
            // The scoped guard already exists; replace its explicit collaborator, not a cached current answer.
            app()->instance(ConsentService::class, new IdentityConsentService);
            app()->forgetInstance(ConsentRevocationHandler::class);
            app()->forgetInstance(PersonalArtifactWriter::class);
            foreach (['fractions', 'outage-new'] as $topic) {
                $this->unavailable(fn () => $this->write(topic: $topic), 'ai.identity.consent_service.current');
            }
            self::assertSame($before, KnowledgeMapEntry::query()->findOrFail($entry->id)->getRawOriginal());
            self::assertSame(1, KnowledgeMapEntry::query()->count());
        });
    }

    public function test_unavailable_erasure_fact_denies_binding_before_mutation(): void
    {
        $this->scope(null, function (): void {
            app()->instance(ErasureReviewSource::class, new PlatformErasureReviewSource);
            $this->unavailable(fn () => $this->write(), 'ai.platform.erasure_review_source.requests');
            self::assertSame(0, KnowledgeMapEntry::query()->count());
            self::assertSame([], $this->consentReads);
        });
    }

    public function test_caller_transaction_is_refused_before_foreign_reads(): void
    {
        $this->scope(null, function (): void {
            DB::beginTransaction();
            try {
                $this->write();
                self::fail('A caller transaction reached foreign topic/consent IO.');
            } catch (LogicException $exception) {
                self::assertSame('Knowledge context must be prepared outside a local transaction.', $exception->getMessage());
            } finally {
                DB::rollBack();
            }
            self::assertSame([], $this->topicReads);
            self::assertSame([], $this->consentReads);
            self::assertSame(0, KnowledgeMapEntry::query()->count());
        });
    }

    public function test_prepared_binding_cannot_cross_tenant_contexts(): void
    {
        $profile = app(UpdateKnowledgeMap::class);
        $prepared = $this->scope($this->school, fn () => $profile->prepare($this->student, $this->discipline, $this->delta()));
        $this->scope(null, function () use ($profile, $prepared): void {
            try {
                $profile->applyPrepared($prepared);
                self::fail('Prepared topic binding crossed tenant contexts.');
            } catch (LogicException $exception) {
                self::assertSame('Prepared knowledge scope changed.', $exception->getMessage());
            }
            self::assertSame([], $this->consentReads);
            self::assertSame(0, KnowledgeMapEntry::query()->count());
        });
    }

    private function scope(?string $school, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), $operation);
    }

    private function current(?string $school, bool $granted): void
    {
        $this->facts->consent($this->parent, $this->student, $school, 'ai_behavior_analysis', $granted);
    }

    private function delta(string $key = 'homework-fractions', string $topic = 'fractions'): KnowledgeRunDelta
    {
        return new KnowledgeRunDelta(topic: $topic, subtopic: null, mastery: 0.5, catalogTopicKey: $key);
    }

    private function write(string $key = 'homework-fractions', string $topic = 'fractions'): KnowledgeMapEntryData
    {
        return app(UpdateKnowledgeMap::class)->applyRunResult($this->student, $this->discipline, $this->delta($key, $topic));
    }

    private function unavailable(callable $operation, string $capability): void
    {
        try {
            $operation();
            self::fail('An unavailable owner fact was treated as an answered fact.');
        } catch (CapabilityUnavailable $exception) {
            self::assertStringContainsString($capability, $exception->getMessage());
        }
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();
            self::fail('Current consent denial allowed an AI binding write.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('consent', $exception->errors());
        }
    }
}
