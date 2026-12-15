<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\Knowledge\KbCandidateQuery;
use ContentStudio\Application\Knowledge\KbResolver;
use ContentStudio\Application\Knowledge\Publication\ArchiveEntry;
use ContentStudio\Application\Knowledge\Publication\KbEntryPublicationActions;
use ContentStudio\Application\Knowledge\Publication\PublicationGuards;
use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\RejectEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator;
use ContentStudio\Infrastructure\Knowledge\KbCacheKey;
use ContentStudio\Infrastructure\Moderation\KbPrescreenAdapter;
use ContentStudio\Tests\Support\KbAuditReadFixture;
use ContentStudio\Tests\Support\KbComponentCapabilities;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;

require_once __DIR__.'/../Support/KbOwnerFixture.php';

/** Actual owner runtime, production catalog by default; no interactive authority or live producer claim. */
#[Group('k1-real')]
final class KbProductionClosureTest extends ServiceTestCase
{
    use KbOwnerFixture;

    private const string ACTOR = '01920000-0000-7000-8000-0000000000b1';

    private KbPrescreenFixture $prescreen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectKbOwner();
        $this->prescreen = new KbPrescreenFixture;
        $this->app->instance(PublicationPrescreen::class, $this->prescreen);
    }

    protected function tearDown(): void
    {
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public function test_default_production_denies_real_entry_points_before_sql_prescreen_or_effects(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
            self::assertSame(realpath(getenv('EDUFY_TEST_APP').'/bootstrap/catalog/capabilities.json'), realpath(ServiceCatalog::path('capabilities.json')));
            $entry = KbEntry::factory()->create(['created_by' => self::ACTOR]);
            $context = new KbContext(scopeIds: [], studentAge: 7);
            $snapshot = $entry->toArray();
            $payload = ['moderated_by' => self::ACTOR, 'moderated_at' => now()->toIso8601String()];
            $generation = app(KbCacheKey::class)->topic($entry->topic_id).':generation';
            Cache::store('central')->put($generation, 'unchanged');
            $attempts = [
                fn () => app(KbPrescreenAdapter::class)->screen($entry->id, $snapshot),
                fn () => app(KbResolver::class)->resolve($entry->topic_id, $context),
                fn () => app(PublishEntry::class)->execute($entry->id, self::ACTOR, $payload),
                fn () => app(RejectEntry::class)->execute($entry->id, self::ACTOR),
                fn () => app(ArchiveEntry::class)->execute($entry->id, self::ACTOR),
                fn () => app(SubmitEntry::class)->execute($entry->id, self::ACTOR),
                fn () => app(LegalPublicationGate::class)->isCleared($entry->id),
                fn () => app(KbResolverPort::class)->resolve($entry->topic_id, $context),
                fn () => app(KbCacheInvalidator::class)->touchTopic($entry->topic_id),
                fn () => app(PublicationGuards::class)->canPublish($snapshot, $payload),
                fn () => app(KbEntryPublicationActions::class)->preparePublish($snapshot, $payload),
                fn () => app(KbCandidateQuery::class)->publishedForTopic($entry->topic_id, 7),
            ];
            $queries = [];
            DB::listen(function ($query) use (&$queries): void {
                $queries[] = $query->sql;
            });
            foreach ($attempts as $index => $attempt) {
                $this->closed(KbComponentCapabilities::IDS[$index], $attempt);
            }
            self::assertSame([], $queries);
            self::assertSame([], $this->prescreen->calls);
            self::assertSame([], $this->prescreen->statusCalls);
            self::assertSame(KbEntryStatus::Draft, $entry->fresh()->status);
            self::assertNull($entry->fresh()->published_basis_id);
            self::assertSame(0, KbPublicationBasis::query()->count());
            self::assertSame(0, KbAuditReadFixture::query()->count());
            self::assertSame(0, DB::table('carrier_outbox')->count());
            self::assertSame('unchanged', Cache::store('central')->get($generation));
        });
    }

    public function test_explicit_component_can_publish_but_restored_production_cannot_republish_or_read_warm_cache(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $production = ServiceCatalog::read('capabilities.json');
            $this->enableKbComponentCapabilities();
            $component = ServiceCatalog::read('capabilities.json');
            $configured = array_fill_keys(KbComponentCapabilities::IDS, true);
            self::assertSame(array_diff_key($production['capabilities'], $configured), array_diff_key($component['capabilities'], $configured));
            self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
            $entry = KbEntry::factory()->create(['created_by' => self::ACTOR]);
            $payload = ['moderated_by' => self::ACTOR, 'moderated_at' => now()->toIso8601String()];
            app(SubmitEntry::class)->execute($entry->id, self::ACTOR);
            app(PublishEntry::class)->execute($entry->id, self::ACTOR, $payload);
            self::assertSame(KbEntryStatus::Published, $entry->fresh()->status);
            $basis = KbPublicationBasis::query()->findOrFail($entry->fresh()->published_basis_id);
            self::assertSame($entry->fresh()->material_revision, $basis->object_revision);
            self::assertSame(hash('sha256', $basis->request['snapshot']['body']), $basis->request['content_hash']);
            $resolver = app(KbResolverPort::class);
            $context = new KbContext(scopeIds: [], studentAge: 7);
            self::assertSame($entry->id, $resolver->resolve($entry->topic_id, $context)->entries[0]->entryId);
            $calls = [$this->prescreen->calls, $this->prescreen->statusCalls];
            $audit = KbAuditReadFixture::query()->count();
            $outbox = DB::table('carrier_outbox')->count();
            $generation = app(KbCacheKey::class)->topic($entry->topic_id).':generation';
            $cachedGeneration = Cache::store('central')->get($generation);
            self::assertIsString($cachedGeneration);
            $cacheKey = app(KbCacheKey::class)->resolve(app(KbCacheKey::class)->topic($entry->topic_id), [], 7, $cachedGeneration);
            self::assertNull(Cache::store('central')->get($cacheKey));

            $school = Selection::single(new IsolationIdentity('school', '01920000-0000-7000-8000-0000000000a1'));
            app(TenantRuntime::class)->run($school, new Purpose('test:kb'), function () use ($resolver, $entry, $context, $cacheKey): void {
                self::assertSame($entry->id, $resolver->resolve($entry->topic_id, $context)->entries[0]->entryId);
                self::assertSame($entry->id, Cache::store('tenant')->get($cacheKey)['entries'][0]['entry_id']);
                self::assertNull(Cache::store('central')->get($cacheKey));
                $this->restoreKbProductionCapabilities();
                $this->closed('content.infrastructure.knowledge.cachedkbresolver.resolve', fn () => $resolver->resolve($entry->topic_id, $context));
            });

            self::assertSame($production, ServiceCatalog::read('capabilities.json'));
            $this->closed('content.application.knowledge.publication.publishentry.execute', fn () => app(PublishEntry::class)->execute($entry->id, self::ACTOR, $payload));
            $this->closed('content.infrastructure.knowledge.cachedkbresolver.resolve', fn () => $resolver->resolve($entry->topic_id, $context));
            $this->closed('content.application.knowledge.kbresolver.resolve', fn () => app(KbResolver::class)->resolve($entry->topic_id, $context));
            self::assertSame($calls, [$this->prescreen->calls, $this->prescreen->statusCalls]);
            self::assertSame($audit, KbAuditReadFixture::query()->count());
            self::assertSame($outbox, DB::table('carrier_outbox')->count());
            self::assertSame($basis->id, $entry->fresh()->published_basis_id);
            self::assertSame($cachedGeneration, Cache::store('central')->get($generation));
        });
    }

    private function closed(string $operation, callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Expected production closure for '.$operation);
        } catch (CapabilityUnavailable $error) {
            self::assertSame($operation, $error->operation);
            self::assertSame('content', $error->owner);
            self::assertSame(ServiceCatalog::read('capabilities.json')['capabilities'][$operation]['reason'], $error->reason);
            self::assertStringContainsString('production publisher authority', $error->reason);
        }
    }
}
