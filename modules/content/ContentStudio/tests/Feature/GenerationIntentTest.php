<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\Content\Pipeline\DispatchGenerationJobs;
use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\CreditReservationRelease;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntGenerationIntent;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\CntStyleProfile;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Providers\ContentProviderBootstrap;
use ContentStudio\Infrastructure\Providers\FakeTtsAdapter;
use ContentStudio\Infrastructure\Providers\FakeVideoGenAdapter;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/** Real committed content SQL and prepared consumer wiring; scripted owners supply no financial/provider ACCEPT. */
#[Group('k1-real')]
final class GenerationIntentTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string ACTOR = '01920000-0000-7000-8000-0000000000b1';

    private const string SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const string OTHER = '01920000-0000-7000-8000-000000000002';

    private const string RESERVATION = '01920000-0000-7000-8000-000000000003';

    private CntModule $module;

    private string $basePath;

    private array $calls = [];

    private array $tasks = [];

    private array $reserves = [];

    private ?string $loseReply = null;

    private string $price = '1.2501';

    private bool $consent = true;

    private bool $deny = false;

    private int $edges = 0;

    private ?\Closure $onReserve = null;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        $this->basePath = $this->app->basePath();
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (['content.billing.consumer', 'content.application.content.pipeline.dispatchgenerationjobs.execute',
            'content.application.content.pipeline.estimateproductioncost.forModule',
            'content.application.content.pipeline.resolvestyleprofile.forModule',
            'content.application.content.providers.resolveprovider.resolveDescriptor',
            'content.application.content.providers.crossbordertransfergate.authorize',
            'content.application.content.providers.dispatchvidgenerationjob.execute',
            'content.infrastructure.pipeline.agentrunnergateway.runAgent',
            'content.infrastructure.pipeline.agentrunnergateway.dispatchVidJob',
            'content.application.content.pipeline.firecontentmoduleedge.execute',
            'content.application.content.pipeline.contentmoduleguards.canGenerate',
            'content.application.content.pipeline.contentmoduleguards.canStoryboard',
            'content.application.content.pipeline.contentmoduleguards.hasActiveOrSucceededJob',
            'content.publication.state_changes',
            'content.application.content.pipeline.contentevents.publish'] as $id) {
            $catalog['capabilities'][$id] = ['owner' => 'content', 'available' => true, 'reason' => 'Named generation intent component only; mandatory ACCEPT remains pending.'];
        }
        $fixture = storage_path('generation-intent-fixture-'.CallContext::uuid());
        mkdir($fixture.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            copy(ServiceCatalog::path($file), $fixture.'/bootstrap/catalog/'.$file);
        }
        file_put_contents($fixture.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $this->app->setBasePath($fixture);
        foreach (['CONTENT_AI_URL' => 'https://ai.invalid', 'CONTENT_AI_CREDENTIAL' => str_repeat('a', 40),
            'EDUFY_WIRE_CONTRACTS' => dirname(__DIR__, 5).'/contracts'] as $name => $value) {
            $saved = getenv($name);
            putenv($name.'='.$value);
            $this->beforeApplicationDestroyed(static fn () => putenv($saved === false ? $name : $name.'='.$saved));
        }
        config()->set(['contentstudio.billing.enabled' => true, 'contentstudio.billing.url' => 'https://billing.invalid',
            'contentstudio.billing.credential.secret' => str_repeat('c', 40)]);
        request()->headers->set('Authorization', 'Bearer named-component-actor-credential');
        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturnCallback(fn (string $key) => match ($key) {
            'content.default_video_provider' => FakeVideoGenAdapter::ADAPTER_NAME,
            'content.default_tts_provider' => FakeTtsAdapter::ADAPTER_NAME_RU,
            'content.allow_cross_border_generation' => $this->consent,
            default => null,
        });
        $this->app->instance(SettingsPort::class, $settings);
        app(ContentProviderBootstrap::class)->registerDefaults();
        $realMachine = app(StateMachinePort::class);
        $machine = $this->createMock(StateMachinePort::class);
        $machine->method('fire')->willReturnCallback(function (string $edge, string $subjectType, string $subjectId, ?string $actor, array $payload) use ($realMachine): string {
            self::assertSame('module.generate', $edge);
            self::assertGreaterThan(0, DB::transactionLevel());
            $this->edges++;

            return $realMachine->fire($edge, $subjectType, $subjectId, $actor, $payload);
        });
        $this->app->instance(StateMachinePort::class, $machine);
        $http = new MockHandler(array_fill(0, 100, fn (RequestInterface $request): Response => $this->reply($request)));
        $stack = HandlerStack::create($http);
        $this->app->bind(WireClient::class, fn ($app, array $parameters) => new WireClient(
            $parameters['catalog'], $parameters['endpoint'], http: new Client(['handler' => $stack])));
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
            $source = KbSource::factory()->create(['created_by' => self::ACTOR]);
            $entry = KbEntry::factory()->create(['source_id' => $source->id, 'created_by' => self::ACTOR,
                'scope_type' => 'org_schools', 'scope_id' => self::SCHOOL]);
            $style = CntStyleProfile::factory()->create(['created_by' => self::ACTOR]);
            $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id, 'style_profile_id' => $style->id]);
            $this->module = CntModule::factory()->create(['course_id' => $course->id, 'status' => 'storyboarded']);
            $script = CntScript::factory()->create(['module_id' => $this->module->id, 'status' => 'approved', 'approved_by' => self::ACTOR]);
            $board = VidStoryboard::factory()->create(['module_id' => $this->module->id, 'script_id' => $script->id, 'status' => 'approved', 'approved_by' => self::ACTOR]);
            VidScene::factory()->create(['storyboard_id' => $board->id]);
        });
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->basePath);
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_lost_reserve_reply_reuses_committed_identity_and_amount_after_price_changes(): void
    {
        $this->loseReply = 'reserve';
        $this->fails(fn () => $this->execute(), CapabilityUnavailable::class);
        self::assertSame('reserving', $this->intent()->state);
        self::assertSame(0, VidGenerationJob::query()->count());
        self::assertSame('storyboarded', $this->module->fresh()->status->value);
        $this->price = '99.0000';
        self::assertSame('generating', $this->execute());
        $reserve = $this->callsFor('/internal/v1/reservations/reserve');
        self::assertCount(2, $reserve);
        self::assertSame($reserve[0], $reserve[1]);
        self::assertSame(50004, $reserve[0]['payload']['amount']['minor_units']);
        self::assertCount(1, $this->reserves);
        self::assertCount(2, $this->tasks);
        self::assertSame(2, VidGenerationJob::query()->count());
        self::assertSame(1, $this->edges);
        $before = count($this->calls);
        self::assertSame('generating', $this->execute());
        self::assertCount($before, $this->calls);
        self::assertArrayNotHasKey('contexts', $this->intent()->toArray());
    }

    public function test_crash_after_reserve_response_replays_without_another_hold(): void
    {
        $crash = true;
        CntGenerationIntent::updating(static function (CntGenerationIntent $row) use (&$crash): void {
            if ($row->state === 'reserved' && $crash) {
                $crash = false;
                throw new RuntimeException('crash after reserve response');
            }
        });
        $this->fails(fn () => $this->execute(), RuntimeException::class);
        self::assertSame('reserving', $this->intent()->state);
        self::assertNull($this->intent()->reservation_id);
        self::assertSame('generating', $this->execute());
        $calls = $this->callsFor('/internal/v1/reservations/reserve');
        self::assertSame($calls[0], $calls[1]);
        self::assertCount(1, $this->reserves);
    }

    public function test_unknown_release_does_not_dispatch_and_reuses_only_the_known_handle(): void
    {
        $this->loseReply = 'release';
        $this->fails(fn () => $this->execute(), CapabilityUnavailable::class);
        self::assertSame('releasing', $this->intent()->state);
        self::assertSame(self::RESERVATION, $this->intent()->reservation_id);
        self::assertSame([], $this->tasks);
        self::assertSame('generating', $this->execute());
        $calls = $this->callsFor('/internal/v1/reservations/release');
        self::assertCount(2, $calls);
        self::assertSame($calls[0], $calls[1]);
        self::assertNotSame($calls[0]['operation_id'], $this->callsFor('/internal/v1/reservations/reserve')[0]['operation_id']);
    }

    public function test_lost_ai_reply_and_local_commit_crash_never_duplicate_tasks_or_generation_jobs(): void
    {
        $this->loseReply = 'request';
        $this->fails(fn () => $this->execute(), CapabilityUnavailable::class);
        self::assertCount(1, $this->tasks);
        self::assertSame(0, VidGenerationJob::query()->count());
        $crash = true;
        CntGenerationIntent::updating(static function (CntGenerationIntent $row) use (&$crash): void {
            if ($row->state === 'dispatching' && $crash) {
                $crash = false;
                throw new RuntimeException('crash after local job insert');
            }
        });
        $this->fails(fn () => $this->execute(), RuntimeException::class);
        self::assertSame(0, VidGenerationJob::query()->count());
        self::assertSame('generating', $this->execute());
        $calls = $this->callsFor('/internal/v1/runs/request');
        self::assertCount(4, $calls);
        self::assertSame($calls[0], $calls[1]);
        self::assertSame($calls[0], $calls[2]);
        self::assertNotSame($calls[0]['operation_id'], $calls[3]['operation_id']);
        self::assertCount(2, $this->tasks);
        self::assertSame(2, VidGenerationJob::query()->count());
        self::assertSame(1, $this->edges);
    }

    public function test_changed_material_and_foreign_tenants_cannot_reuse_an_unresolved_reservation(): void
    {
        $this->loseReply = 'reserve';
        $this->fails(fn () => $this->execute(), CapabilityUnavailable::class);
        $before = count($this->calls);
        foreach ([TenantKey::platform(), new TenantKey('school', self::OTHER)] as $tenant) {
            $this->fails(fn () => app(TenantContext::class)->runFor($tenant,
                fn () => app(DispatchGenerationJobs::class)->execute($this->module->id, self::SCHOOL, ['school' => self::SCHOOL], self::ACTOR)), LogicException::class);
        }
        $this->fails(fn () => $this->execute(self::OTHER), LogicException::class);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL),
            fn () => VidScene::query()->firstOrFail()->update(['description' => 'Changed after unknown reserve']));
        $this->fails(fn () => $this->execute(), LogicException::class);
        self::assertCount($before, $this->calls);
        self::assertCount(1, $this->reserves);
        self::assertSame([], $this->tasks);
    }

    public function test_denial_is_terminal_and_publishes_the_existing_blocked_event_once(): void
    {
        $events = $this->createMock(EventBus::class);
        $events->expects(self::once())->method('publish');
        $this->app->instance(EventBus::class, $events);
        $this->deny = true;
        self::assertNull($this->execute());
        self::assertSame('denied', $this->intent()->state);
        self::assertNull($this->execute());
        self::assertSame([], $this->tasks);
        self::assertSame([], $this->reserves);
        self::assertCount(1, $this->callsFor('/internal/v1/reservations/reserve'));
        self::assertSame([], $this->callsFor('/internal/v1/reservations/release'));
    }

    public function test_zero_estimate_and_consent_keep_the_existing_affordability_semantics(): void
    {
        $this->consent = false;
        self::assertNull($this->execute());
        self::assertSame([], $this->calls);
        $this->consent = true;
        $this->price = '0.0000';
        self::assertSame('generating', $this->execute());
        self::assertSame('0.0000', $this->intent()->estimate);
        self::assertSame([], $this->callsFor('/internal/v1/reservations/reserve'));
        self::assertSame([], $this->callsFor('/internal/v1/reservations/release'));
        self::assertCount(2, $this->tasks);
    }

    public function test_caller_transaction_and_production_staging_refuse_before_creating_intent_or_io(): void
    {
        $this->fails(fn () => DB::transaction(fn () => $this->execute()), LogicException::class);
        foreach (['production', 'staging'] as $environment) {
            $this->app->instance('env', $environment);
            $this->fails(fn () => $this->execute(), CapabilityUnavailable::class);
        }
        self::assertSame([], $this->calls);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL),
            fn () => self::assertSame(0, CntGenerationIntent::query()->count()));
    }

    public function test_release_client_rejects_foreign_school_and_transactions_before_transport(): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
            $release = app()->makeWith(CreditReservationRelease::class, ['context' => new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'school', 'owner' => 'commerce', 'id' => self::SCHOOL, 'purpose' => 'reservations.release'], 'named-credential')]);
            $this->fails(fn () => $release->release(new CreditGateSubject(schoolId: self::OTHER), self::RESERVATION), CapabilityUnavailable::class);
            $this->fails(fn () => DB::transaction(fn () => $release->release(new CreditGateSubject(schoolId: self::SCHOOL), self::RESERVATION)), LogicException::class);
        });
        self::assertSame([], $this->calls);
    }

    public function test_default_off_keeps_the_legacy_gate_without_creating_an_intent(): void
    {
        config()->set('contentstudio.billing.enabled', false);
        request()->headers->remove('Authorization');
        $this->consent = false;
        self::assertNull($this->execute());
        self::assertSame([], $this->calls);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL),
            fn () => self::assertSame(0, CntGenerationIntent::query()->count()));
    }

    public function test_expired_replay_window_and_expired_hold_never_authorize_new_generation(): void
    {
        $this->loseReply = 'reserve';
        $this->fails(fn () => $this->execute(), CapabilityUnavailable::class);
        $before = count($this->calls);
        $pdo = DB::connection('fixture_admin')->getPdo();
        $created = $pdo->prepare('UPDATE content.cnt_generation_intents SET created_at = ? WHERE school_id = ? AND module_id = ?');
        $created->execute([now()->subDays(30), self::SCHOOL, $this->module->id]);
        $this->fails(fn () => $this->execute(), LogicException::class);
        self::assertCount($before, $this->calls);
        $created->execute([now(), self::SCHOOL, $this->module->id]);
        $this->loseReply = 'release';
        $this->fails(fn () => $this->execute(), CapabilityUnavailable::class);
        $pdo->prepare('UPDATE content.cnt_generation_intents SET lease_expires_at = ? WHERE school_id = ? AND module_id = ?')
            ->execute([now()->subSecond(), self::SCHOOL, $this->module->id]);
        $this->fails(fn () => $this->execute(), LogicException::class);
        self::assertSame('expired', $this->intent()->state);
        self::assertSame([], $this->tasks);
    }

    public function test_interleaved_dispatchers_share_the_same_hold_tasks_and_local_receipts(): void
    {
        $this->onReserve = function (): void {
            self::assertSame('generating', $this->execute());
        };
        self::assertSame('generating', $this->execute());
        self::assertCount(1, $this->reserves);
        self::assertCount(2, $this->tasks);
        self::assertSame(2, VidGenerationJob::query()->count());
        self::assertSame(1, $this->edges);
    }

    public function test_a_persisted_module_plan_cannot_be_rebound_to_another_school(): void
    {
        $this->loseReply = 'reserve';
        $this->fails(fn () => $this->execute(), CapabilityUnavailable::class);
        $copy = $this->intent()->replicate();
        $copy->school_id = self::OTHER;
        try {
            app(TenantContext::class)->runFor(new TenantKey('school', self::OTHER), fn () => $copy->save());
            self::fail('A module plan must have one identity across schools.');
        } catch (\PDOException $error) {
            self::assertSame('23505', $error->getCode());
        }
        self::assertCount(1, $this->reserves);
        self::assertSame([], $this->tasks);
    }

    private function execute(string $school = self::SCHOOL): ?string
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school),
            fn () => app(DispatchGenerationJobs::class)->execute($this->module->id, $school, ['school' => $school], self::ACTOR));
    }

    private function intent(): CntGenerationIntent
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), fn () => CntGenerationIntent::query()->firstOrFail());
    }

    private function callsFor(string $path): array
    {
        return array_values(array_map(static fn (array $call): array => $call['body'], array_filter($this->calls, static fn (array $call): bool => $call['path'] === $path)));
    }

    private function fails(callable $action, string $class): void
    {
        try {
            $action();
            self::fail('Expected fail-closed execution.');
        } catch (\Exception $error) {
            self::assertInstanceOf($class, $error, $error->getMessage());
        }
    }

    private function reply(RequestInterface $request): Response
    {
        self::assertSame(0, DB::transactionLevel(), 'No HTTP inside a SQL transaction.');
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $path = $request->getUri()->getPath();
        $this->calls[] = ['path' => $path, 'body' => $body];
        // A second connection observes the committed intent before every read/command, including the first IO.
        $read = DB::connection('fixture_admin')->getPdo()->prepare('SELECT * FROM content.cnt_generation_intents WHERE school_id = ? AND module_id = ?');
        $read->execute([self::SCHOOL, $this->module->id]);
        $row = $read->fetch(\PDO::FETCH_OBJ);
        self::assertNotNull($row);
        self::assertStringNotContainsString('named-component-actor-credential', $row->contexts);
        if ($path === '/internal/v1/agents/read') {
            return $this->success($body, ['agents' => [['agent_code' => $body['payload']['agent_codes'][0], 'credit_price' => $this->price]]]);
        }
        self::assertContains($row->estimate, ['0.0000', '5.0004']);
        $operation = $body['operation_id'];
        if ($path === '/internal/v1/reservations/reserve') {
            self::assertSame('platform', $body['scope']['type']);
            self::assertSame('school:'.self::SCHOOL, $body['payload']['account_ref']);
            if ($this->deny) {
                return new Response(409, [], json_encode(['code' => 'conflict', 'operation_id' => $operation,
                    'correlation_id' => $body['correlation_id'], 'retryable' => false, 'outcome' => 'not_applied',
                    'details' => [['reason' => 'commerce.insufficient_credits']]], JSON_THROW_ON_ERROR));
            }
            $this->reserves[$operation] = self::RESERVATION;
            $result = ['reservation_id' => self::RESERVATION, 'lease_expires_at' => now()->addMinutes(5)->toIso8601ZuluString()];
            $callback = $this->onReserve;
            $this->onReserve = null;
            $callback?->__invoke();
        } elseif ($path === '/internal/v1/reservations/release') {
            self::assertSame(self::RESERVATION, $body['payload']['reservation_id']);
            $result = ['reservation_id' => self::RESERVATION, 'state' => 'released'];
        } else {
            self::assertSame('/internal/v1/runs/request', $path);
            self::assertSame(self::SCHOOL, $body['scope']['id']);
            self::assertContains($row->state, ['affordable', 'dispatching']);
            $this->tasks[$operation] ??= CallContext::uuid();
            $result = ['task_id' => $this->tasks[$operation], 'status' => 'queued', 'reused' => true];
        }
        if ($this->loseReply === basename($path)) {
            $this->loseReply = null;
            throw new RequestException('Owner applied; reply lost', $request);
        }

        return $this->success($body, ['result' => $result], $path === '/internal/v1/runs/request' ? 'pending' : 'done');
    }

    private function success(array $body, array $data, string $status = 'done'): Response
    {
        return new Response($status === 'pending' ? 202 : 200, [], json_encode(['operation_id' => $body['operation_id'], 'status' => $status, 'revision' => null, 'data' => $data], JSON_THROW_ON_ERROR));
    }
}
