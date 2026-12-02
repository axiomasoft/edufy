<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\Knowledge\KbCandidateQuery;
use ContentStudio\Application\Knowledge\KbResolver;
use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Application\Knowledge\Publication\WithdrawKbRevision;
use ContentStudio\Application\Ports\Ai\SessionKnowledgePort;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Application\Ports\School\ClassDirectory;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbRevisionWithdrawal;
use ContentStudio\Infrastructure\Knowledge\CachedKbResolver;
use ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator;
use ContentStudio\Infrastructure\Knowledge\KbCacheKey;
use ContentStudio\Tests\Support\KbAuditReadFixture;
use ContentStudio\Tests\Support\KbClassDirectoryFixture;
use ContentStudio\Tests\Support\KbComponentCapabilities;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use DateTimeImmutable;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\FencedConsumer;
use Edufy\Outbox\Relay;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\KbWithdrawalTransportFixture;
use Edufy\Tools\Testing\TransportPublicationFixture;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

use function ContentStudio\Tests\Support\publishKbOwnerEntry;

require_once __DIR__.'/../Support/KbOwnerFixture.php';
require_once dirname(__DIR__, 5).'/tools/testing/TransportPublicationFixture.php';
require_once dirname(__DIR__, 5).'/tools/testing/KbWithdrawalTransportFixture.php';

/** Actual content_runtime LOGIN, committed owner publication/SQL delivery; remote producer and prescreen are named fixtures. */
#[Group('k1-real')]
final class KbRevisionWithdrawalTest extends ServiceTestCase
{
    use KbOwnerFixture;

    private const ACTOR = '01920000-0000-7000-8000-0000000000b1';

    private KbPrescreenFixture $prescreen;

    private array $invalidationLevels = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectKbOwner();
        OwnerRuntimeFixture::resetTransport('moderation');
        $this->enableKbComponentCapabilities();
        $this->prescreen = new KbPrescreenFixture;
        $this->app->instance(PublicationPrescreen::class, $this->prescreen);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('pgsql');
        DB::purge('kb_racer');
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public function test_actual_publication_then_fenced_withdrawal_removes_text_from_candidates_cold_warm_and_session_reads(): void
    {
        $this->scope(function (): void {
            self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
            $entry = $this->published('r1');
            $resolver = app(KbResolverPort::class);
            $context = new KbContext(scopeIds: []);
            self::assertCount(1, $resolver->resolve($entry->topic_id, $context)->entries);
            self::assertStringContainsString('r1', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, null, null)['text']);
            // The warm payload survives failed generation invalidation. Its SQL guard must still deny the old text.
            $this->failInvalidation();
            $event = $this->event($entry);
            $this->deliver($event);
            self::assertSame([0], $this->invalidationLevels);
            self::assertSame(KbEntryStatus::Archived, $entry->fresh()->status);
            self::assertSame('withdrawn', KbRevisionWithdrawal::query()->sole()->effect);
            self::assertSame(1, DB::table('carrier_inbox')->where('event_id', $event->eventId)->count());
            self::assertSame('completed', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
            self::assertSame([], app(KbCandidateQuery::class)->publishedForTopic($entry->topic_id, null)->all());
            self::assertSame([], $resolver->resolve($entry->topic_id, $context)->entries);
            self::assertSame([], app(KbResolver::class)->resolve($entry->topic_id, $context)->entries);
            self::assertSame('', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, null, null)['text']);
            $audit = KbAuditReadFixture::query()->where('action', 'kb_entry.withdrawal_recorded')->sole();
            self::assertNull($audit->actor_id);
            self::assertSame(1, DB::table('carrier_outbox')->whereRaw("payload->>'action' = ?", ['kb_entry.withdrawal_recorded'])->count());
            $this->restoreKbProductionCapabilities();
            foreach (KbComponentCapabilities::IDS as $id) {
                self::assertFalse(ServiceCatalog::read('capabilities.json')['capabilities'][$id]['available']);
            }
        });
    }

    public function test_replacement_r2_survives_late_r1_revoke_duplicate_and_reordered_events(): void
    {
        $this->scope(function (): void {
            $r1 = $this->published('r1');
            $old = $this->event($r1);
            $r2 = $this->published('r2', ['topic_id' => $r1->topic_id]);
            self::assertSame(2, $r2->version);
            $this->deliver($old);
            $this->deliver($this->event($r1));
            self::assertSame(0, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            self::assertSame('retained_current', KbRevisionWithdrawal::query()->sole()->effect);
            self::assertSame(KbEntryStatus::Published, $r2->fresh()->status);
            self::assertStringContainsString('r2', app(SessionKnowledgePort::class)->forTopic($r1->topic_id, null, null)['text']);
            self::assertStringNotContainsString('r1', app(SessionKnowledgePort::class)->forTopic($r1->topic_id, null, null)['text']);
            $this->deliver($this->event($r2));
            // Duplicate old revision after the newer withdrawal does not resurrect either revision.
            $this->deliver($this->event($r1));
            self::assertSame('', app(SessionKnowledgePort::class)->forTopic($r1->topic_id, null, null)['text']);
            self::assertSame(2, KbRevisionWithdrawal::query()->count());
            self::assertSame(2, KbAuditReadFixture::query()->where('action', 'kb_entry.withdrawal_recorded')->count());
        });
    }

    public function test_consumer_remains_effective_with_production_publication_read_and_helper_admissions_closed(): void
    {
        $this->scope(function (): void {
            $entry = $this->published('closed');
            $event = $this->event($entry);
            $this->restoreKbProductionCapabilities();
            $this->deliver($event);
            self::assertSame(KbEntryStatus::Archived, $entry->fresh()->status);
            self::assertSame('withdrawn', KbRevisionWithdrawal::query()->sole()->effect);
            foreach (KbComponentCapabilities::IDS as $id) {
                self::assertFalse(ServiceCatalog::read('capabilities.json')['capabilities'][$id]['available']);
            }
        });
    }

    public function test_warm_cache_cannot_mask_local_authority_outage(): void
    {
        $this->scope(function (): void {
            $entry = $this->published('authority');
            $resolver = app(KbResolverPort::class);
            $context = new KbContext(scopeIds: []);
            self::assertCount(1, $resolver->resolve($entry->topic_id, $context)->entries);
            $offline = true;
            DB::connection()->beforeExecuting(function (string $sql) use (&$offline): void {
                if ($offline && str_contains($sql, 'kb_publication_bases')) {
                    throw new RuntimeException('owner authority outage fixture');
                }
            });
            try {
                $resolver->resolve($entry->topic_id, $context);
                self::fail('A warm payload is not authority during SQL outage.');
            } catch (RuntimeException $error) {
                self::assertSame('owner authority outage fixture', $error->getMessage());
            } finally {
                $offline = false;
            }
            self::assertCount(1, $resolver->resolve($entry->topic_id, $context)->entries);
        });
    }

    public function test_same_entry_material_r2_survives_old_accepted_r1_event(): void
    {
        $this->scope(function (): void {
            $entry = KbEntry::factory()->create(['created_by' => self::ACTOR]);
            app(SubmitEntry::class)->execute($entry->id, self::ACTOR);
            $old = $this->event($entry, basis: KbPublicationBasis::query()->sole());
            $entry->update(['content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['marker' => 'material-r2']]]]]);
            app(PublishEntry::class)->execute($entry->id, self::ACTOR, ['moderated_by' => self::ACTOR, 'moderated_at' => now()->toIso8601String()]);
            self::assertSame(2, $entry->fresh()->material_revision);
            $this->deliver($old);
            self::assertSame('retained_current', KbRevisionWithdrawal::query()->sole()->effect);
            self::assertSame(KbEntryStatus::Published, $entry->fresh()->status);
            self::assertStringContainsString('material-r2', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, null, null)['text']);
        });
    }

    public function test_local_audit_outage_rolls_back_effect_tombstone_inbox_and_intent_then_exhausted_delivery_replays(): void
    {
        $this->scope(function (): void {
            $entry = $this->published('retry');
            $event = $this->event($entry);
            $audit = app(AuditPort::class);
            $failed = Mockery::mock(AuditPort::class);
            $failed->shouldReceive('write')->andThrow(new RuntimeException('owner audit outage fixture'));
            $this->app->instance(AuditPort::class, $failed);
            $this->deliver($event);
            self::assertSame('pending', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
            self::assertSame(KbEntryStatus::Published, $entry->fresh()->status);
            self::assertSame(0, KbRevisionWithdrawal::query()->count());
            self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $event->eventId)->count());
            self::assertSame(0, DB::table('carrier_outbox')->whereRaw("payload->>'action' = ?", ['kb_entry.withdrawal_recorded'])->count());
            for ($attempt = 2; $attempt <= FencedConsumer::MAX_ATTEMPTS; $attempt++) {
                OwnerRuntimeFixture::due($event->eventId);
                self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            }
            self::assertSame('dead', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
            self::assertSame(0, KbRevisionWithdrawal::query()->count());
            $this->app->instance(AuditPort::class, $audit);
            self::assertTrue(DB::selectOne('SELECT integration.replaydelivery(?::uuid, ?) AS replayed', [$event->eventId, WithdrawKbRevision::CONSUMER])->replayed);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            self::assertSame('completed', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
            self::assertSame('', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, null, null)['text']);
        });
    }

    public function test_duplicate_fact_after_inbox_retention_and_reader_rebuild_keeps_authority_during_cache_outage_and_refill(): void
    {
        $this->scope(function (): void {
            $entry = $this->published('replay');
            app(KbResolverPort::class)->resolve($entry->topic_id, new KbContext(scopeIds: []));
            $this->failInvalidation();
            $this->deliver($this->event($entry));
            DB::table('carrier_inbox')->where('consumer_key', WithdrawKbRevision::CONSUMER)->delete();
            $this->deliver($this->event($entry));
            self::assertSame(1, KbRevisionWithdrawal::query()->count());
            self::assertSame(1, KbAuditReadFixture::query()->where('action', 'kb_entry.withdrawal_recorded')->count());
            $cache = Mockery::mock(Repository::class);
            $cache->shouldReceive('get', 'put')->andReturnUsing(function (): never {
                self::assertSame(0, DB::transactionLevel());
                throw new RuntimeException('cache outage fixture');
            });
            $cold = new CachedKbResolver(app(KbResolver::class), $cache, new KbCacheKey);
            self::assertSame([], $cold->resolve($entry->topic_id, new KbContext(scopeIds: []))->entries);
            self::assertSame([], app(KbResolverPort::class)->resolve($entry->topic_id, new KbContext(scopeIds: []))->entries);
            try {
                // A projection rebuild cannot republish a tombstoned pointer even below the application state guard.
                DB::transaction(fn () => DB::getPdo()->prepare("UPDATE kb_entries SET status = 'published' WHERE id = ?")->execute([$entry->id]));
                self::fail('Rebuild must preserve withdrawal authority.');
            } catch (\PDOException $error) {
                self::assertSame('23514', $error->getCode());
            }
        });
    }

    public function test_late_inflight_allow_cannot_publish_after_cross_connection_withdrawal_has_committed(): void
    {
        $this->scope(function (): void {
            $entry = KbEntry::factory()->create(['created_by' => self::ACTOR]);
            app(SubmitEntry::class)->execute($entry->id, self::ACTOR);
            $event = $this->event($entry, basis: KbPublicationBasis::query()->sole());
            TransportPublicationFixture::publish($event, 'moderation', WithdrawKbRevision::CONSUMER);
            config()->set('database.connections.kb_racer', config('database.connections.pgsql'));
            $calls = 0;
            $this->prescreen->onStatus = function (array $result) use ($entry, &$calls): array {
                if (++$calls !== 2) {
                    return $result;
                }
                $racer = DB::connection('kb_racer');
                self::assertSame('content_runtime', $racer->selectOne('SELECT session_user AS login')->login);
                $racer->transaction(fn () => $racer->table('kb_entries')->where('id', $entry->id)->lock('FOR UPDATE NOWAIT')->first());
                DB::setDefaultConnection('kb_racer');
                try {
                    self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
                } finally {
                    DB::setDefaultConnection('pgsql');
                }

                return $result; // Stale positive network reply arrives after the durable local revoke.
            };
            try {
                app(PublishEntry::class)->execute($entry->id, self::ACTOR, ['moderated_by' => self::ACTOR, 'moderated_at' => now()->toIso8601String()]);
                self::fail('Late allow cannot undo withdrawal.');
            } catch (LogicException $error) {
                self::assertStringContainsString('withdrawn', $error->getMessage());
            }
            self::assertNull($entry->fresh()->published_basis_id);
            self::assertSame('publication_blocked', KbRevisionWithdrawal::query()->sole()->effect);
            self::assertSame('', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, null, null)['text']);
        });
    }

    public function test_withdrawal_compares_under_the_current_publication_lock_and_retries_without_partial_effect(): void
    {
        $this->scope(function (): void {
            $entry = $this->published('locked');
            $event = $this->event($entry);
            TransportPublicationFixture::publish($event, 'moderation', WithdrawKbRevision::CONSUMER);
            config()->set('database.connections.kb_racer', config('database.connections.pgsql'));
            DB::connection('kb_racer')->statement("SET lock_timeout = '250ms'");
            DB::beginTransaction();
            KbEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            DB::setDefaultConnection('kb_racer');
            try {
                app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1);
                self::assertSame(0, KbRevisionWithdrawal::query()->count());
                self::assertSame('pending', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
            } finally {
                DB::setDefaultConnection('pgsql');
                DB::rollBack();
            }
            OwnerRuntimeFixture::due($event->eventId);
            app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1);
            self::assertSame('completed', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
            self::assertSame('', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, null, null)['text']);
        });
    }

    public static function invalidBinding(): array
    {
        return ['wrong verdict' => [['verdict_id' => '01920000-0000-7000-8000-0000000000ff']],
            'wrong revision' => [['object_revision' => 2]], 'extra invented field' => [['object_id' => 'invented']],
            'wrong school' => [['school_id' => '01920000-0000-7000-8000-0000000000ff']]];
    }

    #[DataProvider('invalidBinding')]
    public function test_invalid_binding_never_removes_unrelated_material_or_false_acks(array $changes): void
    {
        $this->scope(function () use ($changes): void {
            $entry = $this->published('safe');
            $event = $this->event($entry, $changes);
            $this->deliver($event);
            self::assertSame('pending', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
            self::assertSame(0, KbRevisionWithdrawal::query()->count());
            self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $event->eventId)->count());
            self::assertStringContainsString('safe', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, null, null)['text']);
        });
    }

    public static function invalidOrigin(): array
    {
        return ['foreign publisher' => ['publisher_role', 'content_runtime', 'producer_identity_unavailable'],
            'legacy publisher' => ['publisher_role', null, 'producer_identity_unavailable'],
            'legacy lost scope' => ['explicit_platform', false, 'origin_scope_unavailable']];
    }

    #[DataProvider('invalidOrigin')]
    public function test_transport_quarantines_invalid_concrete_origin_before_effect(string $field, mixed $value, string $reason): void
    {
        $this->scope(function () use ($field, $value, $reason): void {
            $entry = $this->published('safe');
            $event = $this->event($entry);
            TransportPublicationFixture::publish($event, 'moderation', WithdrawKbRevision::CONSUMER);
            KbWithdrawalTransportFixture::invalidateOrigin($event->eventId, $field, $value);
            app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1);
            $delivery = OwnerRuntimeFixture::deliveries($event->eventId)[0];
            self::assertSame('dead', $delivery->state);
            self::assertSame($reason, $delivery->last_error);
            self::assertSame(0, KbRevisionWithdrawal::query()->count());
            self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $event->eventId)->count());
            self::assertStringContainsString('safe', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, null, null)['text']);
        });
    }

    public function test_legacy_without_custody_is_quarantined_by_readers_and_unresolved_delivery_is_not_completion(): void
    {
        $this->scope(function (): void {
            $entry = KbEntry::factory()->published(self::ACTOR)->create(['created_by' => self::ACTOR]);
            self::assertSame([], app(KbResolverPort::class)->resolve($entry->topic_id, new KbContext(scopeIds: []))->entries);
            $event = new EventEnvelopeData((string) Str::uuid7(), 'moderation.verdict.revoked', 1, new DateTimeImmutable,
                null, ['type' => 'system', 'id' => null], ['verdict_id' => (string) Str::uuid7(), 'owner' => 'content', 'object_revision' => 1]);
            $this->deliver($event);
            self::assertSame('pending', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
            self::assertSame(0, KbRevisionWithdrawal::query()->count());
            self::assertNull($entry->fresh()->published_basis_id);
        });
    }

    public function test_other_owner_disposition_is_audited_without_claiming_kb_withdrawal_and_school_binding_is_exact(): void
    {
        $school = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
            $entry = $this->published('school', ['scope_type' => 'org_schools', 'scope_id' => $school]);
            $event = $this->event($entry, ['owner' => 'community']);
            $this->deliver($event);
            self::assertSame('completed', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
            self::assertSame(1, KbAuditReadFixture::query()->where('action', 'kb_entry.withdrawal_ignored_other_owner')->count());
            self::assertSame(0, KbRevisionWithdrawal::query()->count());
            self::assertStringContainsString('school', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, $school, null)['text']);
            $this->deliver($this->event($entry));
            self::assertSame('', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, $school, null)['text']);
        });
    }

    public function test_authenticated_other_school_envelope_cannot_resolve_or_remove_this_schools_basis(): void
    {
        $schoolA = (string) Str::uuid7();
        $schoolB = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $schoolA), function () use ($schoolA, $schoolB): void {
            $entry = $this->published('school-a', ['scope_type' => 'org_schools', 'scope_id' => $schoolA]);
            $matching = $this->event($entry);
            $wrong = new EventEnvelopeData((string) Str::uuid7(), $matching->name, 1, new DateTimeImmutable,
                $schoolB, $matching->actor, [...$matching->payload, 'school_id' => $schoolB]);
            $this->deliver($wrong);
            self::assertSame('pending', OwnerRuntimeFixture::deliveries($wrong->eventId)[0]->state);
            self::assertSame(0, KbRevisionWithdrawal::query()->count());
            self::assertStringContainsString('school-a', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, $schoolA, null)['text']);
            $this->deliver($matching);
            self::assertSame('', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, $schoolA, null)['text']);
        });
    }

    public function test_class_scope_uses_exact_accepted_school_and_withdraws_warmed_session_without_school_io_under_lock(): void
    {
        $school = (string) Str::uuid7();
        $class = (string) Str::uuid7();
        $this->app->instance(ClassDirectory::class, new KbClassDirectoryFixture([$class => $school]));
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $class): void {
            $entry = publishKbOwnerEntry(['created_by' => self::ACTOR, 'scope_type' => 'org_classes', 'scope_id' => $class,
                'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['marker' => 'class-kb']]]]], schoolId: $school);
            self::assertStringContainsString('class-kb', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, $school, $class)['text']);
            self::assertSame('', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, (string) Str::uuid7(), $class)['text']);
            $this->failInvalidation();
            $this->deliver($this->event($entry));
            self::assertSame([0], $this->invalidationLevels);
            self::assertSame('', app(SessionKnowledgePort::class)->forTopic($entry->topic_id, $school, $class)['text']);
        });
    }

    private function published(string $marker, array $attributes = []): KbEntry
    {
        return publishKbOwnerEntry(['created_by' => self::ACTOR,
            'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['marker' => $marker]]]], ...$attributes]);
    }

    private function event(KbEntry $entry, array $changes = [], ?KbPublicationBasis $basis = null): EventEnvelopeData
    {
        $basis ??= KbPublicationBasis::query()->findOrFail($entry->fresh()->published_basis_id);

        return new EventEnvelopeData((string) Str::uuid7(), 'moderation.verdict.revoked', 1, new DateTimeImmutable,
            $basis->school_id, ['type' => 'system', 'id' => null], ['verdict_id' => $basis->verdict_id, 'owner' => 'content',
                'object_revision' => $basis->object_revision, 'school_id' => $basis->school_id, ...$changes]);
    }

    private function deliver(EventEnvelopeData $event): void
    {
        TransportPublicationFixture::publish($event, 'moderation', WithdrawKbRevision::CONSUMER);
        self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
    }

    private function failInvalidation(): void
    {
        $cache = Mockery::mock(Repository::class);
        $cache->shouldReceive('put')->andReturnUsing(function (): never {
            $this->invalidationLevels[] = DB::transactionLevel();
            throw new RuntimeException('invalidation outage fixture');
        });
        $this->app->instance(KbCacheInvalidator::class, new KbCacheInvalidator($cache, new KbCacheKey));
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $operation);
    }
}
