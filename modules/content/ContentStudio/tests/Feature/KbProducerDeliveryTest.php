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
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbRevisionWithdrawal;
use ContentStudio\Infrastructure\Clients\Moderation\HttpPublicationPrescreen;
use ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator;
use ContentStudio\Infrastructure\Knowledge\KbCacheKey;
use ContentStudio\Tests\Support\KbComponentCapabilities;
use ContentStudio\Tests\Support\KbOwnerFixture;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\FencedConsumer;
use Edufy\Outbox\Relay;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\KbProducerTransportFixture;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Support/KbOwnerFixture.php';
require_once dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
require_once dirname(__DIR__, 5).'/tools/testing/KbProducerTransportFixture.php';

/** Real owner apps/HTTP/SQL/runtime roles; local catalog and canonical human attribution are named test fixtures. */
#[Group('k1-real')]
final class KbProducerDeliveryTest extends ServiceTestCase
{
    use KbOwnerFixture;

    private const ACTOR = '01920000-0000-7000-8000-0000000000b1';

    private OwnerApplications $owners;

    private HttpPublicationPrescreen $prescreen;

    private string|false $savedRuntimes;

    private array $observations = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectKbOwner();
        OwnerRuntimeFixture::resetTransport('moderation');
        // Fresh, explicitly local catalog per case. This is never a production catalog cutover.
        KbProducerTransportFixture::freshLocalCatalog();
        $this->savedRuntimes = getenv('EDUFY_TEST_RUNTIME_APPS');
        $runtimes = json_decode($this->savedRuntimes, true, flags: JSON_THROW_ON_ERROR);
        $runtimes['content'] = ['username' => getenv('EDUFY_TEST_OWNER_RUNTIME'),
            'password' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'database_owner' => getenv('DB_USERNAME')];
        putenv('EDUFY_TEST_RUNTIME_APPS='.json_encode($runtimes, JSON_THROW_ON_ERROR));
        $this->owners = new OwnerApplications;
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('moderation', [['caller' => 'content', 'sha256' => hash('sha256', $secret),
            'testing' => true, 'operations' => ['moderation.prescreen.request', 'moderation.prescreen.status']]]);
        $context = static fn (string $purpose, ?string $school): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(),
            $school === null ? ['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => $purpose]
                : ['type' => 'school', 'id' => $school]);
        $this->prescreen = new HttpPublicationPrescreen(new WireClient(new ContractCatalog(dirname(__DIR__, 5).'/contracts'),
            new OwnerEndpoint('content', 'moderation', $url, $secret, true)), $context);
        $this->app->instance(PublicationPrescreen::class, $this->prescreen);
        $this->enableKbComponentCapabilities();
    }

    protected function tearDown(): void
    {
        $this->owners->stop();
        DB::purge('kb_outage');
        putenv($this->savedRuntimes === false ? 'EDUFY_TEST_RUNTIME_APPS' : 'EDUFY_TEST_RUNTIME_APPS='.$this->savedRuntimes);
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public function test_real_request_human_confirmation_revoke_outbox_relay_and_guarded_readers(): void
    {
        $this->scope(function (): void {
            $entry = $this->published('producer-r1');
            $basis = $this->basis($entry);
            self::assertCount(1, app(KbResolverPort::class)->resolve($entry->topic_id, new KbContext(scopeIds: []))->entries);
            self::assertStringContainsString('producer-r1', $this->text($entry));
            $failed = $this->producer('revoke', $basis, ['fail_outbox' => true]);
            self::assertTrue($failed['value']['rolled_back']);
            self::assertSame('allowed', $failed['verdict']['verdict']);
            self::assertSame(2, $failed['verdict']['revision']);
            self::assertSame([], $failed['outbox']);
            self::assertSame(0, $failed['audit_count']);
            $event = $this->revoke($basis);
            $this->relay($event);
            // Failed cache invalidation leaves the already warm payload in place.
            $cache = Mockery::mock(Repository::class);
            $cache->shouldReceive('put')->andThrow(new RuntimeException('Named cache invalidation outage.'));
            $this->app->instance(KbCacheInvalidator::class, new KbCacheInvalidator($cache, new KbCacheKey));
            $this->restoreKbProductionCapabilities();
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            foreach (KbComponentCapabilities::IDS as $id) {
                self::assertFalse(ServiceCatalog::read('capabilities.json')['capabilities'][$id]['available']);
            }
            $this->enableKbComponentCapabilities();
            self::assertSame(KbEntryStatus::Archived, $entry->fresh()->status);
            self::assertSame('withdrawn', KbRevisionWithdrawal::query()->sole()->effect);
            self::assertSame([], app(KbCandidateQuery::class)->publishedForTopic($entry->topic_id, null)->all());
            self::assertSame([], app(KbResolver::class)->resolve($entry->topic_id, new KbContext(scopeIds: []))->entries);
            self::assertSame([], app(KbResolverPort::class)->resolve($entry->topic_id, new KbContext(scopeIds: []))->entries);
            self::assertSame('', $this->text($entry));
            $this->completed($event);
            $this->record('actual-producer-readers');
        });
    }

    public function test_r2_survives_late_r1_and_reversed_revoke_delivery_with_duplicate_producer_relay(): void
    {
        $this->scope(function (): void {
            $r1 = $this->published('late-r1');
            $r2 = $this->published('current-r2', ['topic_id' => $r1->topic_id]);
            self::assertSame(2, $r2->version);
            $old = $this->revoke($this->basis($r1));
            $this->relay($old);
            // A producer restart/revoke replay must retain one outbox and one SQL delivery.
            self::assertSame($old, $this->revoke($this->basis($r1)));
            $this->producer('relay', extra: ['retry_append' => $old]);
            self::assertCount(1, OwnerRuntimeFixture::deliveries($old));
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            self::assertSame('retained_current', KbRevisionWithdrawal::query()->sole()->effect);
            self::assertSame(KbEntryStatus::Published, $r2->fresh()->status);
            self::assertStringContainsString('current-r2', $this->text($r2));
            self::assertStringNotContainsString('late-r1', $this->text($r2));
            $this->completed($old);
            $new = $this->revoke($this->basis($r2));
            $this->relay($new);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($new);
            $this->producer('relay', extra: ['retry_append' => $old]);
            self::assertSame(0, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            self::assertSame(2, KbRevisionWithdrawal::query()->count());
            self::assertSame('', $this->text($r2));

            // A second lane publishes both revokes before consuming, then applies r2 before r1.
            $a = $this->published('reorder-r1');
            $b = $this->published('reorder-r2', ['topic_id' => $a->topic_id]);
            $ea = $this->revoke($this->basis($a));
            $eb = $this->revoke($this->basis($b));
            $this->relay($ea);
            $this->assertPublication($eb);
            KbProducerTransportFixture::defer($ea);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($eb);
            OwnerRuntimeFixture::due($ea);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($ea);
            self::assertSame('', $this->text($b));
            self::assertSame(4, KbRevisionWithdrawal::query()->count());
            $this->record('late-duplicate-reordered');
        });
    }

    public function test_actual_sql_outage_retries_exhausts_dlq_and_recovers_without_false_completion(): void
    {
        $this->scope(function (): void {
            $entry = $this->published('sql-outage');
            $event = $this->revoke($this->basis($entry));
            $this->relay($event);
            self::assertNull($this->publication($event)->delivered_at);
            self::assertStringContainsString('sql-outage', $this->text($entry));
            config()->set('database.connections.kb_outage', DB::connection()->getConfig());
            $blocker = DB::connection('kb_outage');
            self::assertNotSame(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, $blocker->selectOne('SELECT pg_backend_pid() AS pid')->pid);
            $blocker->beginTransaction();
            $blocker->statement('LOCK TABLE carrier_audit IN ACCESS EXCLUSIVE MODE');
            DB::statement("SET lock_timeout = '150ms'");
            try {
                for ($attempt = 1; $attempt <= FencedConsumer::MAX_ATTEMPTS; $attempt++) {
                    if ($attempt > 1) {
                        OwnerRuntimeFixture::due($event); // Named clock fixture, no alteration of attempts/state/lease/recipients.
                    }
                    self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
                    $delivery = OwnerRuntimeFixture::deliveries($event)[0];
                    self::assertSame($attempt, $delivery->attempts);
                    self::assertSame($attempt === FencedConsumer::MAX_ATTEMPTS ? 'dead' : 'pending', $delivery->state);
                    self::assertNull($this->publication($event)->delivered_at);
                    self::assertSame(KbEntryStatus::Published, $entry->fresh()->status);
                    self::assertSame(0, KbRevisionWithdrawal::query()->count());
                    self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $event)->count());
                    if ($attempt < FencedConsumer::MAX_ATTEMPTS) {
                        self::assertGreaterThan(time(), strtotime($delivery->available_at));
                        self::assertSame(0, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
                    }
                    $this->observations[] = ['attempt' => $attempt, 'delivery' => $delivery];
                }
                self::assertSame('exhausted', $delivery->disposition);
            } finally {
                $blocker->rollBack();
                DB::statement('SET lock_timeout = DEFAULT');
            }
            self::assertSame(0, DB::table('carrier_outbox')->whereRaw("payload->>'action' = ?", ['kb_entry.withdrawal_recorded'])->count());
            self::assertTrue(DB::selectOne('SELECT integration.replaydelivery(?::uuid, ?) AS replayed', [$event, WithdrawKbRevision::CONSUMER])->replayed);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($event);
            self::assertSame('', $this->text($entry));
            self::assertSame(1, KbRevisionWithdrawal::query()->count());
            self::assertSame(1, DB::table('carrier_outbox')->whereRaw("payload->>'action' = ?", ['kb_entry.withdrawal_recorded'])->count());
            $this->record('sql-outage-exhausted-recovery');
        });
    }

    public function test_competing_processes_and_lost_claim_recovery_respect_the_same_delivery_fence(): void
    {
        $this->scope(function (): void {
            $entry = $this->published('concurrent');
            $event = $this->revoke($this->basis($entry));
            $this->relay($event);
            $barrier = storage_path('kb-consumers-'.Str::uuid7());
            $a = $this->worker(['barrier' => $barrier]);
            $b = $this->worker(['barrier' => $barrier]);
            $a->start();
            $b->start();
            try {
                $deadline = microtime(true) + 15;
                while (count(glob($barrier.'.*')) !== 2) {
                    if (microtime(true) > $deadline || ! $a->isRunning() || ! $b->isRunning()) {
                        self::fail('Consumer barriers failed: '.$a->getErrorOutput().$b->getErrorOutput());
                    }
                    usleep(10_000);
                }
                touch($barrier);
                $a->wait();
                $b->wait();
                self::assertTrue($a->isSuccessful(), $a->getErrorOutput());
                self::assertTrue($b->isSuccessful(), $b->getErrorOutput());
                $left = json_decode($a->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $right = json_decode($b->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                self::assertNotSame($left['pid'], $right['pid']);
                self::assertNotSame($left['backend_pid'], $right['backend_pid']);
                self::assertSame(1, $left['value'] + $right['value']);
                foreach ([$left, $right] as $result) {
                    self::assertSame('content_runtime', $result['login']);
                    self::assertFalse($result['foreign_moderation_loaded']);
                }
                $this->observations[] = ['simultaneous_consumers' => [$left, $right]];
            } finally {
                touch($barrier);
                $a->stop();
                $b->stop();
            }
            $this->completed($event);
            self::assertSame(1, KbRevisionWithdrawal::query()->count());
            $next = $this->published('lost-claim');
            $lost = $this->revoke($this->basis($next));
            $this->relay($lost);
            $process = $this->worker(['action' => 'claim']);
            $process->mustRun(); // Process exits with a durable claim, before any local effect/inbox/ACK.
            $claim = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['value'][0];
            self::assertSame($lost, $claim['event_id']);
            DB::select('SELECT integration.regconsumer(?)', [WithdrawKbRevision::CONSUMER]);
            config()->set('database.connections.kb_outage', DB::connection()->getConfig());
            $contender = DB::connection('kb_outage');
            $contender->statement("SET lock_timeout = '150ms'");
            DB::beginTransaction();
            try {
                self::assertCount(1, DB::select('SELECT * FROM integration.lockdelivery(?::uuid, ?, ?::uuid)', [$lost, WithdrawKbRevision::CONSUMER, $claim['lease_token']]));
                try {
                    $contender->select('SELECT * FROM integration.reclaimdelivery(?::uuid, ?)', [$lost, WithdrawKbRevision::CONSUMER]);
                    self::fail('A reclaim must wait for the actual held delivery lock.');
                } catch (QueryException $error) {
                    self::assertSame('55P03', $error->errorInfo[0]);
                }
            } finally {
                DB::rollBack();
            }
            KbProducerTransportFixture::expireLease($lost); // Named elapsed lease clock fixture only.
            $reclaimed = DB::select('SELECT lease_token::text FROM integration.reclaimdelivery(?::uuid, ?)', [$lost, WithdrawKbRevision::CONSUMER])[0];
            self::assertNotSame($claim['lease_token'], $reclaimed->lease_token);
            app(Relay::class)->deliver($lost, $claim['lease_token'], WithdrawKbRevision::CONSUMER);
            self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $lost)->count());
            self::assertSame(KbEntryStatus::Published, $next->fresh()->status);
            self::assertNull($this->publication($lost)->delivered_at);
            app(Relay::class)->deliver($lost, $reclaimed->lease_token, WithdrawKbRevision::CONSUMER);
            $this->completed($lost);
            self::assertSame('', $this->text($next));
            $this->record('physical-concurrency-lost-claim');
        });
    }

    public function test_empty_v1_catalog_is_not_backfilled_or_changed_by_current_registry_or_relay(): void
    {
        $this->scope(function (): void {
            $old = $this->published('empty-catalog-old');
            $event = $this->revoke($this->basis($old));
            $this->producer('relay', extra: ['empty_catalog_fixture' => true]);
            self::assertSame('{}', $this->publication($event)->recipients);
            self::assertSame([], OwnerRuntimeFixture::deliveries($event));
            $new = $this->published('empty-catalog-new');
            $latest = $this->revoke($this->basis($new));
            $current = $this->producer('relay');
            self::assertSame([WithdrawKbRevision::CONSUMER], $current['value']['recipients']);
            foreach ([$event, $latest] as $id) {
                self::assertSame('{}', $this->publication($id)->recipients);
                self::assertSame([], OwnerRuntimeFixture::deliveries($id));
                self::assertNull($this->publication($id)->delivered_at);
                $this->observations[] = ['empty_catalog_publication' => $this->publication($id)];
            }
            self::assertSame(0, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            self::assertSame(0, KbRevisionWithdrawal::query()->count());
            // Named local publications expose the missing delivery honestly; production admissions remain closed.
            self::assertStringContainsString('empty-catalog-old', $this->text($old));
            self::assertStringContainsString('empty-catalog-new', $this->text($new));
            $this->record('empty-catalog-applicability-negative');
        });
    }

    public function test_real_module_verdict_without_kb_custody_remains_unresolved_and_legacy_text_is_denied(): void
    {
        $this->scope(function (): void {
            $request = ['owner' => 'content', 'object_type' => 'module', 'object_id' => (string) Str::uuid7(),
                'object_revision' => 1, 'content_hash' => hash('sha256', 'module fixture'), 'snapshot' => ['body' => 'module fixture'],
                'age_band' => 'adult', 'surface' => 'unknown', 'minor_surface' => false, 'school_id' => null];
            $held = $this->prescreen->request($request, (string) Str::uuid7());
            $this->producer('resolve', extra: ['verdict' => $held['prescreen_id']]);
            $revoked = $this->producer('revoke', extra: ['verdict' => $held['prescreen_id']]);
            $event = $revoked['outbox'][0]['id'];
            $this->relay($event);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            self::assertSame('pending', OwnerRuntimeFixture::deliveries($event)[0]->state);
            self::assertNull($this->publication($event)->delivered_at);
            self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $event)->count());
            self::assertSame(0, KbRevisionWithdrawal::query()->count());
            $legacy = KbEntry::factory()->published(self::ACTOR)->create(['created_by' => self::ACTOR]);
            self::assertSame('', $this->text($legacy));
            $this->record('module-legacy-quarantine');
        });
    }

    private function published(string $marker, array $attributes = []): KbEntry
    {
        $entry = KbEntry::factory()->create(['created_by' => self::ACTOR,
            'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['marker' => $marker]]]], ...$attributes]);
        app(SubmitEntry::class)->execute($entry->id, self::ACTOR);
        $basis = KbPublicationBasis::query()->where('entry_id', $entry->id)->sole();
        self::assertNull($basis->accepted_at);
        self::assertSame(KbEntryStatus::PendingModeration, $entry->fresh()->status);
        $held = $this->prescreen->request($basis->request, $basis->id);
        self::assertSame('held', $held['verdict']);
        self::assertFalse($held['complete']);
        self::assertStringNotContainsString($marker, $this->text($entry));
        $this->producer('resolve', extra: ['verdict' => $held['prescreen_id']]);
        $metadata = $this->prescreen->status($held['prescreen_id'], null);
        self::assertArrayNotHasKey('content_out', $metadata);
        self::assertSame(2, $metadata['revision']);
        try {
            $this->prescreen->request($basis->request, $basis->id);
            self::fail('The original held operation cannot replay an allow after human completion.');
        } catch (CapabilityUnavailable) {
            // Publication uses its stable confirmation operation against the identical material below.
        }
        app(PublishEntry::class)->execute($entry->id, self::ACTOR, ['moderated_by' => self::ACTOR, 'moderated_at' => now()->toIso8601String()]);
        $entry->refresh();
        $accepted = $this->basis($entry);
        self::assertSame($held['prescreen_id'], $accepted->verdict_id);
        self::assertSame(2, $accepted->verdict_revision);
        $actual = $this->producer('inspect', $accepted)['verdict'];
        foreach (['owner' => 'content', 'object_type' => 'kb_entry', 'object_id' => $entry->id,
            'object_revision' => $entry->material_revision, 'content_hash' => hash('sha256', $accepted->request['snapshot']['body']),
            'school_id' => null, 'policy_version' => 1] as $key => $value) {
            self::assertSame($value, $actual[$key]);
        }

        return $entry;
    }

    private function basis(KbEntry $entry): KbPublicationBasis
    {
        return KbPublicationBasis::query()->findOrFail($entry->fresh()->published_basis_id);
    }

    private function producer(string $action, ?KbPublicationBasis $basis = null, array $extra = []): array
    {
        $result = $this->owners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/kb-producer.php',
            ['action' => $action, 'actor' => self::ACTOR, ...($basis === null ? [] : ['verdict' => $basis->verdict_id]), ...$extra]);
        self::assertSame('moderation_runtime', $result['login']);
        self::assertNotSame(getmypid(), $result['pid']);
        self::assertFalse($result['foreign_content_loaded']);
        self::assertSame(0, $result['transaction_level']);
        $this->observations[] = ['producer_action' => $action, 'result' => $result];

        return $result;
    }

    private function revoke(KbPublicationBasis $basis): string
    {
        $result = $this->producer('revoke', $basis, ['expected_revision' => 2]);
        self::assertSame('revoked', $result['verdict']['status']);
        self::assertSame('rejected', $result['verdict']['verdict']);
        self::assertSame(3, $result['verdict']['revision']);
        self::assertCount(1, $result['outbox']);
        self::assertSame(1, $result['audit_count']);
        $row = $result['outbox'][0];
        self::assertEquals(['verdict_id' => $basis->verdict_id, 'owner' => 'content', 'object_revision' => $basis->object_revision],
            json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR));

        return $row['id'];
    }

    private function relay(string $event): void
    {
        $result = $this->producer('relay');
        self::assertNotEmpty($result['audit_markers']);
        foreach ($result['audit_markers'] as $marker) {
            self::assertSame('dead', $marker['status']);
            self::assertSame('producer_identity_unavailable', $marker['last_error']);
            self::assertNull($marker['relayed_at']);
            self::assertNull($marker['delivered_at']);
            self::assertFalse(KbProducerTransportFixture::publicationExists($marker['id']));
        }
        $this->assertPublication($event);
    }

    private function assertPublication(string $event): void
    {
        $publication = $this->publication($event);
        self::assertSame('moderation_runtime', $publication->publisher_role);
        self::assertTrue($publication->explicit_platform);
        self::assertNull($publication->school_id);
        self::assertSame('{'.WithdrawKbRevision::CONSUMER.'}', $publication->recipients);
        $deliveries = OwnerRuntimeFixture::deliveries($event);
        self::assertCount(1, $deliveries);
        self::assertSame(WithdrawKbRevision::CONSUMER, $deliveries[0]->consumer_key);
        $this->observations[] = ['publication' => $publication, 'deliveries' => $deliveries];
    }

    private function completed(string $event): void
    {
        $this->assertPublication($event);
        self::assertSame('completed', OwnerRuntimeFixture::deliveries($event)[0]->state);
        self::assertNotNull($this->publication($event)->delivered_at);
        self::assertSame(1, DB::table('carrier_inbox')->where('event_id', $event)->where('consumer_key', WithdrawKbRevision::CONSUMER)->count());
    }

    private function publication(string $event): object
    {
        return KbProducerTransportFixture::publication($event);
    }

    private function text(KbEntry $entry): string
    {
        return app(SessionKnowledgePort::class)->forTopic($entry->topic_id, null, null)['text'];
    }

    private function worker(array $input): Process
    {
        $env = getenv();
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR)['content'];
        $env = array_replace($env, ['EDUFY_TEST_PROVIDERS' => '', 'EDUFY_TEST_APP' => dirname(__DIR__, 5).'/apps/content',
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => 'content',
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded']);
        $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/kb-delivery.php', json_encode($input, JSON_THROW_ON_ERROR)], dirname(__DIR__, 5), $env);
        $process->setTimeout(30);

        return $process;
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $operation);
    }

    private function record(string $case): void
    {
        $directory = dirname(__DIR__, 5).'/storage/hybrid/content-knowledge-producer-delivery/runs/'.getenv('TEST_RUN_ID');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents($directory.'/'.$case.'.json', json_encode(['case' => $case,
            'run_id' => getenv('TEST_RUN_ID'), 'consumer_login' => DB::selectOne('SELECT session_user AS login')->login,
            'observations' => $this->observations], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }
}
