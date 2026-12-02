<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\Content\Classification\CourseAgeRating;
use ContentStudio\Application\Content\Library\ResolveLibrarySegment;
use ContentStudio\Application\Content\Publication\ModuleMaterialQa;
use ContentStudio\Application\Content\Publication\ModulePublicationBinding;
use ContentStudio\Application\Content\Publication\ModuleReadAuthority;
use ContentStudio\Application\Content\Publication\PrepareModulePublication;
use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Application\Knowledge\Publication\WithdrawKbRevision;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Application\Ports\Ai\SessionKnowledgePort;
use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModulePrescreenBinding;
use ContentStudio\Domain\Content\Models\CntModulePrescreenObservation;
use ContentStudio\Domain\Content\Models\CntModulePrescreenRequest;
use ContentStudio\Domain\Content\Models\CntModulePublication;
use ContentStudio\Domain\Content\Models\CntModuleRevisionWithdrawal;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbRevisionWithdrawal;
use ContentStudio\Infrastructure\Clients\Moderation\HttpPublicationPrescreen;
use ContentStudio\Infrastructure\Content\PublishedModuleEloquentReader;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\ModulePublicationForeignFixture;
use ContentStudio\Tests\Support\ModulePublicationOwnerFixture;
use ContentStudio\Tests\Support\ModuleQaAuditRow;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Support/ModulePublicationOwnerFixture.php';
require_once dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
require_once dirname(__DIR__, 5).'/tools/testing/KbProducerTransportFixture.php';

/** Real owner apps/HTTP/SQL/runtime roles; local catalog and canonical human attribution are named test fixtures. */
#[Group('k1-real')]
final class ModuleRevisionWithdrawalTest extends ServiceTestCase
{
    use KbOwnerFixture, ModulePublicationOwnerFixture;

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
        $foreign = new ModulePublicationForeignFixture;
        foreach ([ProductionProvenance::class, AgentTaskReader::class, EntitlementPort::class] as $port) {
            $this->app->instance($port, $foreign);
        }
        $this->enableModulePublicationComponent();
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (['content.infrastructure.content.publishedmoduleeloquentreader.isPublished',
            'content.application.content.library.resolvelibrarysegment.resolveForTopic',
            'content.application.content.classification.courseagerating.of'] as $id) {
            $catalog['capabilities'][$id]['available'] = true;
        }
        file_put_contents(ServiceCatalog::path('capabilities.json'), json_encode($catalog, JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        $this->owners->stop();
        $this->restoreModulePublicationComponent();
        DB::purge('kb_outage');
        putenv($this->savedRuntimes === false ? 'EDUFY_TEST_RUNTIME_APPS' : 'EDUFY_TEST_RUNTIME_APPS='.$this->savedRuntimes);
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public function test_actual_module_publish_revoke_enforces_module_clip_library_and_age_readers(): void
    {
        $this->scope(function (): void {
            $module = $this->publishedModule();
            $topic = $module->course->kbEntry->topic_id;
            self::assertTrue(app(PublishedModuleEloquentReader::class)->isPublished($module->id));
            self::assertNotNull(app(ResolveLibrarySegment::class)->resolveForTopic($topic));
            self::assertNotNull(app(CourseAgeRating::class)->of($module->course_id));
            $event = $this->revokeModule($module);
            $this->relay($event);
            $rows = array_merge(...array_map(static fn ($o) => $o['result']['outbox'] ?? [], $this->observations));
            $row = collect($rows)->firstWhere('id', $event);
            try {
                DB::transaction(function () use ($event, $row): void {
                    app(WithdrawKbRevision::class)->handle(new EventEnvelopeData($event, 'moderation.verdict.revoked', 1, new DateTimeImmutable, null,
                        ['type' => 'service', 'id' => null], json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR)));
                    throw new RuntimeException('diagnostic intentional rollback');
                });
            } catch (RuntimeException $error) {
                self::assertSame('diagnostic intentional rollback', $error->getMessage());
            }
            self::assertSame(0, CntModuleRevisionWithdrawal::query()->count());
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($event);
            self::assertSame(ContentModuleStatus::Archived, $module->fresh()->status);
            self::assertSame('withdrawn', CntModuleRevisionWithdrawal::query()->sole()->effect);
            self::assertFalse(app(PublishedModuleEloquentReader::class)->isPublished($module->id));
            self::assertNull(app(ResolveLibrarySegment::class)->resolveForTopic($topic));
            self::assertNull(app(CourseAgeRating::class)->of($module->course_id));
            self::assertSame(1, DB::table('carrier_outbox')->whereRaw("payload->>'action' = ?", ['content.module.withdrawal_recorded'])->count());
            $this->record('actual-module-readers');
        });
    }

    public function test_revoke_during_final_status_reply_must_fence_first_publication(): void
    {
        $this->scope(function (): void {
            $module = $this->readyRealModule();
            $event = null;
            $calls = 0;
            $wire = $this->prescreen;
            $callback = function (array $result) use (&$calls, &$event): void {
                if (++$calls !== 2) {
                    return;
                }
                self::assertSame(0, DB::transactionLevel());
                self::assertSame(0, CntModulePrescreenObservation::query()->where('kind', 'accepted')->count());
                $revoked = $this->producer('revoke', extra: ['verdict' => $result['prescreen_id'], 'expected_revision' => 2]);
                $event = $revoked['outbox'][0]['id'];
                $this->relay($event);
                self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
                self::assertSame('completed', OwnerRuntimeFixture::deliveries($event)[0]->state);
                self::assertSame('publication_blocked', CntModuleRevisionWithdrawal::query()->sole()->effect);
                self::assertSame(1, DB::table('carrier_inbox')->where('event_id', $event)->count());
                self::assertNotNull($this->publication($event)->delivered_at);
                $this->record('late-final-status-before-first-accept');
            };
            $this->app->instance(PublicationPrescreen::class, new class($wire, $callback) implements PublicationPrescreen
            {
                public function __construct(private PublicationPrescreen $wire, private \Closure $afterStatus) {}

                public function request(array $request, string $operationId): array
                {
                    return $this->wire->request($request, $operationId);
                }

                public function status(string $prescreenId, ?string $schoolId): array
                {
                    $result = $this->wire->status($prescreenId, $schoolId);
                    ($this->afterStatus)($result);

                    return $result; // Real allowed metadata captured before the actual revoke/delivery.
                }
            });
            try {
                app(PublishModule::class)->execute($module->id, self::ACTOR);
            } catch (CapabilityUnavailable|\LogicException) {
                // The required behavior is local rejection of the now stale allowed response.
            }
            self::assertNotNull($event);
            $this->observations[] = ['after_late_allow' => ['status' => $module->fresh()->status->value,
                'accepted' => CntModulePrescreenObservation::query()->where('kind', 'accepted')->count(),
                'pointers' => CntModulePublication::query()->where('module_id', $module->id)->count(),
                'tombstones' => CntModuleRevisionWithdrawal::query()->count(),
                'module_reader' => app(PublishedModuleEloquentReader::class)->isPublished($module->id),
                'Library_reader' => app(ResolveLibrarySegment::class)->resolveForTopic($module->course->kbEntry->topic_id),
                'delivery' => OwnerRuntimeFixture::deliveries($event)]];
            $this->record('late-final-status-after-first-accept');
            self::assertSame(ContentModuleStatus::QaPending, $module->fresh()->status, 'A consumed revoke before local acceptance must fence the late allow.');
            self::assertSame(0, CntModulePublication::query()->where('module_id', $module->id)->count());
        });
    }

    public function test_existing_kb_catalog_delivers_both_kb_and_module_effects_with_production_closed(): void
    {
        $this->scope(function (): void {
            $kb = $this->published('already-enrolled-kb');
            $kbEvent = $this->revoke($this->basis($kb));
            $this->relay($kbEvent); // Enroll/pin the existing stable v1 recipient before any module event.
            $module = $this->publishedModule();
            $moduleEvent = $this->revokeModule($module);
            $this->relay($moduleEvent);
            $this->restoreModulePublicationComponent();
            $this->restoreKbProductionCapabilities();
            self::assertFalse(ServiceCatalog::read('capabilities.json')['capabilities']['content.publication.state_changes']['available'] ?? false);
            self::assertSame(2, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 2));
            foreach ([$kbEvent, $moduleEvent] as $id) {
                $this->completed($id);
            }
            self::assertSame(KbEntryStatus::Archived, $kb->fresh()->status);
            self::assertSame(ContentModuleStatus::Archived, $module->fresh()->status);
            self::assertSame(1, KbRevisionWithdrawal::query()->count());
            self::assertSame(1, CntModuleRevisionWithdrawal::query()->count());
            $this->record('same-pinned-catalog-kb-module');
        });
    }

    public function test_same_module_r2_retained_after_late_accepted_r1_then_reversed_revokes_and_duplicates(): void
    {
        $this->scope(function (): void {
            [$module, $old] = $this->moduleWithOldAcceptedRevision();
            $event = $this->producer('revoke', extra: ['verdict' => $old['prescreen_id'], 'expected_revision' => 2])['outbox'][0]['id'];
            $this->relay($event);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($event);
            self::assertSame('retained_current', CntModuleRevisionWithdrawal::query()->sole()->effect);
            self::assertTrue(app(PublishedModuleEloquentReader::class)->isPublished($module->id));
            $this->producer('relay', extra: ['retry_append' => $event]);
            self::assertSame(0, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            self::assertCount(1, OwnerRuntimeFixture::deliveries($event));
            $latest = $this->revokeModule($module);
            $this->relay($latest);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($latest);
            self::assertFalse(app(PublishedModuleEloquentReader::class)->isPublished($module->id));

            [$other, $prior] = $this->moduleWithOldAcceptedRevision();
            $ea = $this->producer('revoke', extra: ['verdict' => $prior['prescreen_id'], 'expected_revision' => 2])['outbox'][0]['id'];
            $eb = $this->revokeModule($other);
            $this->relay($ea);
            $this->assertPublication($eb);
            KbProducerTransportFixture::defer($ea);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($eb);
            OwnerRuntimeFixture::due($ea);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($ea);
            self::assertFalse(app(PublishedModuleEloquentReader::class)->isPublished($other->id));
            self::assertSame(4, CntModuleRevisionWithdrawal::query()->count());
            $this->record('same-object-r2-late-r1-reordered-duplicates');
        });
    }

    private function moduleWithOldAcceptedRevision(): array
    {
        $module = $this->readyRealModule();
        $prepared = app(ModulePublicationBinding::class)->prepare($module->id);
        $old = $prepared['result'];
        self::assertSame(0, CntModulePublication::query()->where('module_id', $module->id)->count());
        $module->update(['title' => 'new material after accepted r1 prescreen']);
        $this->readyRealModule($module);
        app(PublishModule::class)->execute($module->id, self::ACTOR);
        self::assertGreaterThan($old['object_revision'], $module->fresh()->material_revision);
        self::assertTrue(app(PublishedModuleEloquentReader::class)->isPublished($module->id));

        return [$module->refresh(), $old];
    }

    public function test_stale_library_candidate_is_rechecked_after_concurrent_revoke_and_scope_is_not_leaked(): void
    {
        $this->scope(function (): void {
            $module = $this->publishedModule();
            $topic = $module->course->kbEntry->topic_id;
            app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()), function () use ($module, $topic): void {
                self::assertFalse(app(PublishedModuleEloquentReader::class)->isPublished($module->id));
                self::assertNull(app(ResolveLibrarySegment::class)->resolveForTopic($topic));
            });
            $event = $this->revokeModule($module);
            $this->relay($event);
            $intercepted = false;
            DB::listen(function ($query) use (&$intercepted): void {
                if ($intercepted || ! str_starts_with($query->sql, 'select "vid_assets".*')) {
                    return;
                }
                $intercepted = true;
                self::assertSame(0, DB::transactionLevel());
                self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            });
            self::assertNull(app(ResolveLibrarySegment::class)->resolveForTopic($topic));
            self::assertTrue($intercepted);
            $this->completed($event);
            self::assertNull((new ResolveLibrarySegment)->resolveForTopic($topic));
            $this->record('stale-reader-and-scope');
        });
    }

    public function test_replay_after_inbox_retention_and_projection_rebuild_cannot_erase_tombstone_or_republish(): void
    {
        $this->scope(function (): void {
            $module = $this->publishedModule();
            $event = $this->revokeModule($module);
            $this->relay($event);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($event);
            $tombstone = CntModuleRevisionWithdrawal::query()->sole();
            $before = [DB::table('carrier_outbox')->count(), ModuleQaAuditRow::query()->count()];
            DB::table('carrier_inbox')->where('event_id', $event)->delete(); // Named elapsed-retention fixture only.
            $rows = array_merge(...array_map(static fn ($o) => $o['result']['outbox'] ?? [], $this->observations));
            $row = collect($rows)->firstWhere('id', $event);
            DB::transaction(fn () => app(WithdrawKbRevision::class)->handle(new EventEnvelopeData($event, 'moderation.verdict.revoked', 1,
                new DateTimeImmutable, null, ['type' => 'service', 'id' => null], json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR))));
            self::assertSame($before, [DB::table('carrier_outbox')->count(), ModuleQaAuditRow::query()->count()]);
            self::assertSame($tombstone->id, CntModuleRevisionWithdrawal::query()->sole()->id);
            foreach ([fn () => DB::getPdo()->prepare("UPDATE cnt_modules SET status = 'published' WHERE id = ?")->execute([$module->id]),
                fn () => $tombstone->delete(), fn () => $tombstone->update(['effect' => 'retained_current']),
                fn () => CntModulePublication::query()->where('module_id', $module->id)->delete()] as $attempt) {
                try {
                    DB::transaction($attempt);
                    self::fail('Immutable custody/rebuild protection must reject this operation.');
                } catch (PDOException $error) {
                    self::assertSame('23514', $error->getCode());
                }
            }
            self::assertFalse(app(PublishedModuleEloquentReader::class)->isPublished($module->id));
            self::assertNull((new ResolveLibrarySegment)->resolveForTopic($module->course->kbEntry->topic_id));
            $this->record('retained-inbox-replay-rebuild');
        });
    }

    public function test_empty_module_withdrawal_rollback_reinstall(): void
    {
        $this->scope(function (): void {
            OwnerRuntimeFixture::restore();
            $this->withdrawalMigration()->down();
            self::assertFalse(Schema::hasTable('cnt_module_revision_withdrawals'));
            $this->withdrawalMigration()->up();
            self::assertSame(0, CntModuleRevisionWithdrawal::query()->count());
            self::assertSame(0, CntModulePrescreenBinding::query()->count());
            $this->record('empty-migration');
        });
    }

    public function test_used_accepted_prescreen_binding_custody_is_immutable_and_blocks_rollback(): void
    {
        $this->scope(function (): void {
            $module = $this->readyRealModule();
            app(ModulePublicationBinding::class)->prepare($module->id);
            $seal = CntModulePrescreenBinding::query()->sole();
            foreach ([fn () => $seal->delete(), fn () => $seal->update(['request_id' => (string) Str::uuid7()])] as $attempt) {
                try {
                    DB::transaction($attempt);
                    self::fail('Accepted prescreen binding is immutable.');
                } catch (PDOException $error) {
                    self::assertSame('23514', $error->getCode());
                }
            }
            OwnerRuntimeFixture::restore();
            try {
                $this->withdrawalMigration()->down();
                self::fail('Used prescreen custody must survive rollback.');
            } catch (PDOException $error) {
                self::assertSame('23514', $error->getCode());
            }
            self::assertNotNull($seal->fresh());
            $this->record('empty-and-used-custody-migration');
        });
    }

    private function withdrawalMigration(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_10_17_080000_create_module_revision_withdrawals.php';
    }

    public function test_actual_sql_outage_retries_exhausts_dlq_and_recovers_without_false_completion(): void
    {
        $this->scope(function (): void {
            $entry = $this->publishedModule();
            $event = $this->revokeModule($entry);
            $this->relay($event);
            self::assertNull($this->publication($event)->delivered_at);
            self::assertTrue(app(PublishedModuleEloquentReader::class)->isPublished($entry->id));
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
                    self::assertSame(ContentModuleStatus::Published, $entry->fresh()->status);
                    self::assertSame(0, CntModuleRevisionWithdrawal::query()->count());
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
            self::assertSame(0, DB::table('carrier_outbox')->whereRaw("payload->>'action' = ?", ['content.module.withdrawal_recorded'])->count());
            self::assertTrue(DB::selectOne('SELECT integration.replaydelivery(?::uuid, ?) AS replayed', [$event, WithdrawKbRevision::CONSUMER])->replayed);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($event);
            self::assertFalse(app(PublishedModuleEloquentReader::class)->isPublished($entry->id));
            self::assertSame(1, CntModuleRevisionWithdrawal::query()->count());
            self::assertSame(1, DB::table('carrier_outbox')->whereRaw("payload->>'action' = ?", ['content.module.withdrawal_recorded'])->count());
            $this->record('sql-outage-exhausted-recovery');
        });
    }

    public function test_competing_processes_and_lost_claim_recovery_respect_the_same_delivery_fence(): void
    {
        $this->scope(function (): void {
            $entry = $this->publishedModule();
            $event = $this->revokeModule($entry);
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
            self::assertSame(1, CntModuleRevisionWithdrawal::query()->count());
            $next = $this->publishedModule();
            $lost = $this->revokeModule($next);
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
            self::assertSame(ContentModuleStatus::Published, $next->fresh()->status);
            self::assertNull($this->publication($lost)->delivered_at);
            app(Relay::class)->deliver($lost, $reclaimed->lease_token, WithdrawKbRevision::CONSUMER);
            $this->completed($lost);
            self::assertFalse(app(PublishedModuleEloquentReader::class)->isPublished($next->id));
            $this->record('physical-concurrency-lost-claim');
        });
    }

    public function test_current_module_pointer_lock_keeps_delivery_unresolved_without_partial_effect(): void
    {
        $this->scope(function (): void {
            $module = $this->publishedModule();
            $event = $this->revokeModule($module);
            $this->relay($event);
            config()->set('database.connections.kb_outage', DB::connection()->getConfig());
            $blocker = DB::connection('kb_outage');
            $blocker->beginTransaction();
            $blocker->select('SELECT id FROM cnt_modules WHERE id = ? FOR UPDATE', [$module->id]);
            DB::statement("SET lock_timeout = '150ms'");
            try {
                self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
                self::assertSame('pending', OwnerRuntimeFixture::deliveries($event)[0]->state);
                self::assertSame(0, CntModuleRevisionWithdrawal::query()->count());
                self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $event)->count());
                self::assertSame(ContentModuleStatus::Published, $module->fresh()->status);
                self::assertNull($this->publication($event)->delivered_at);
            } finally {
                $blocker->rollBack();
                DB::statement('SET lock_timeout = DEFAULT');
            }
            OwnerRuntimeFixture::due($event);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            $this->completed($event);
            self::assertSame(ContentModuleStatus::Archived, $module->fresh()->status);
            $this->record('current-publication-pointer-lock');
        });
    }

    public function test_real_revoke_without_accepted_module_custody_stays_unresolved_and_cannot_publish(): void
    {
        $this->scope(function (): void {
            $published = $this->publishedModule();
            $unknown = $this->readyRealModule(); // Actual held response and QA, but no owner-accepted allowed response.
            $request = CntModulePrescreenRequest::query()->where('module_id', $unknown->id)->sole();
            $response = CntModulePrescreenObservation::query()->where('request_id', $request->id)->where('kind', 'response')->sole();
            $event = $this->producer('revoke', extra: ['verdict' => $response->result['prescreen_id'], 'expected_revision' => 2])['outbox'][0]['id'];
            $this->relay($event);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            self::assertSame('pending', OwnerRuntimeFixture::deliveries($event)[0]->state);
            self::assertNull($this->publication($event)->delivered_at);
            self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $event)->count());
            self::assertSame(0, CntModuleRevisionWithdrawal::query()->count());
            try {
                app(PublishModule::class)->execute($unknown->id, self::ACTOR);
                self::fail('Unconfirmed/revoked material must not publish.');
            } catch (CapabilityUnavailable) {
                self::assertSame(ContentModuleStatus::QaPending, $unknown->fresh()->status);
            }
            self::assertTrue(app(PublishedModuleEloquentReader::class)->isPublished($published->id));
            $this->record('unaccepted-module-quarantine');
        });
    }

    public function test_ambiguous_local_object_binding_is_rejected_without_effect_or_false_ack(): void
    {
        $this->scope(function (): void {
            $first = $this->publishedModule();
            $other = $this->readyRealModule();
            $firstRequest = CntModulePrescreenRequest::query()->where('module_id', $first->id)->sole();
            $otherRequest = CntModulePrescreenRequest::query()->where('module_id', $other->id)->sole();
            $allowed = CntModulePrescreenObservation::query()->where('request_id', $firstRequest->id)->where('kind', 'response')->orderByDesc('sequence')->firstOrFail();
            self::assertSame($otherRequest->request['object_revision'], $allowed->result['object_revision']);
            // Deliberate contradictory local response-custody fixture only: never a positive provider approval.
            // Actual production owner code never reassigns this verdict to the other object.
            $corrupt = CntModulePrescreenObservation::query()->create(['request_id' => $otherRequest->id, 'school_id' => null,
                'kind' => 'response', 'operation_id' => $otherRequest->id, 'result' => $allowed->result]);
            CntModulePrescreenBinding::query()->create(['request_id' => $otherRequest->id, 'response_id' => $corrupt->id, 'school_id' => null]);
            $event = $this->revokeModule($first);
            $this->relay($event);
            self::assertSame(1, app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1));
            self::assertSame('pending', OwnerRuntimeFixture::deliveries($event)[0]->state);
            self::assertNull($this->publication($event)->delivered_at);
            self::assertSame(0, CntModuleRevisionWithdrawal::query()->count());
            self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $event)->count());
            self::assertSame(ContentModuleStatus::Published, $first->fresh()->status);
            self::assertSame(ContentModuleStatus::QaPending, $other->fresh()->status);
            $this->record('ambiguous-binding-quarantine-negative-fixture');
        });
    }

    public function test_default_production_module_readers_and_authority_helper_deny_before_sql(): void
    {
        $this->scope(function (): void {
            $module = $this->publishedModule();
            $topic = $module->course->kbEntry->topic_id;
            $this->restoreModulePublicationComponent();
            $this->restoreKbProductionCapabilities();
            $queries = [];
            DB::listen(function ($query) use (&$queries): void {
                $queries[] = $query->sql;
            });
            foreach ([fn () => app(PublishedModuleEloquentReader::class)->isPublished($module->id),
                fn () => app(ModuleReadAuthority::class)->allows($module->id),
                fn () => app(ResolveLibrarySegment::class)->resolveForTopic($topic),
                fn () => app(CourseAgeRating::class)->of($module->course_id)] as $read) {
                try {
                    $read();
                    self::fail('Default production module readers/helpers must remain closed.');
                } catch (CapabilityUnavailable) {
                    self::assertTrue(true);
                }
            }
            self::assertSame([], $queries);
            $this->record('production-read-helper-admissions-before-sql');
        });
    }

    private function publishedModule(): CntModule
    {
        $module = $this->readyRealModule();
        app(PublishModule::class)->execute($module->id, self::ACTOR);
        self::assertSame(ContentModuleStatus::Published, $module->fresh()->status);
        self::assertSame(1, CntModulePublication::query()->where('module_id', $module->id)->count());

        return $module->refresh();
    }

    private function readyRealModule(?CntModule $module = null): CntModule
    {
        $module ??= $this->moduleQaMaterial(self::ACTOR);
        app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::Approved, true);
        app(PrepareModulePublication::class)->execute($module->id);
        app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::Approved, true);
        try {
            app(PublishModule::class)->execute($module->id, self::ACTOR);
            self::fail('Mandatory real platform prescreen must hold.');
        } catch (CapabilityUnavailable) {
            self::assertSame(ContentModuleStatus::QaPending, $module->fresh()->status);
        }
        $request = CntModulePrescreenRequest::query()->where('module_id', $module->id)->where('qa_id', app(ModuleMaterialQa::class)->currentApproved($module->id)->id)->sole();
        $response = CntModulePrescreenObservation::query()->where('request_id', $request->id)->where('kind', 'response')->sole();
        self::assertSame('held', $response->result['verdict']);
        $this->producer('resolve', extra: ['verdict' => $response->result['prescreen_id']]);

        return $module->refresh();
    }

    private function revokeModule(CntModule $module): string
    {
        $pointer = CntModulePublication::query()->where('module_id', $module->id)->sole();
        $accepted = CntModulePrescreenObservation::query()->findOrFail($pointer->accepted_id);
        $result = $this->producer('revoke', extra: ['verdict' => $accepted->result['verdict']['prescreen_id'], 'expected_revision' => 2]);
        self::assertCount(1, $result['outbox']);
        self::assertEquals(['verdict_id' => $accepted->result['verdict']['prescreen_id'], 'owner' => 'content',
            'object_revision' => $accepted->result['verdict']['object_revision']], json_decode($result['outbox'][0]['payload'], true, flags: JSON_THROW_ON_ERROR));

        return $result['outbox'][0]['id'];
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
        self::assertSame('completed', OwnerRuntimeFixture::deliveries($event)[0]->state, json_encode(OwnerRuntimeFixture::deliveries($event), JSON_THROW_ON_ERROR));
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
        $directory = dirname(__DIR__, 5).'/storage/hybrid/content-module-revision-withdrawal/runs/'.getenv('TEST_RUN_ID');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents($directory.'/'.$case.'.json', json_encode(['case' => $case,
            'run_id' => getenv('TEST_RUN_ID'), 'consumer_login' => DB::selectOne('SELECT session_user AS login')->login,
            'observations' => $this->observations], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }
}
