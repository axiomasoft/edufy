<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Events;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\FencedConsumer;
use Edufy\Outbox\Jobs\OutboxPublishedJob;
use Edufy\Testing\OwnerRuntimeFixture;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use Platform\Application\Events\EventRegistryReader;
use Platform\Contracts\Cancellable;
use Platform\Domain\Models\DomainEventInbox;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\DeadLetterStore;
use Platform\Infrastructure\Outbox\DomainEventDeliveryJob;
use Platform\Infrastructure\Outbox\OutboxRelay;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class DomainEventsTest extends TestCase
{
    private array $definition;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Schema::create('fixture_event_effects', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id');
            $table->string('consumer');
        });
        OwnerRuntimeFixture::connect();
        OwnerRuntimeFixture::resetTransport('platform');
        $this->definition = [
            'name' => 'platform.fixture.created', 'schema_version' => 1, 'owner_module' => 'Platform',
            'class' => FixtureEvent::class,
            'payload_fields' => [['name' => 'entity_id', 'type' => 'uuid'], ['name' => 'reason', 'type' => 'enum', 'values' => ['created']]],
            'emitters' => ['Platform.fixture'], 'subscribers' => ['platform.first', 'platform.second'],
            'cancellable' => false, 'status' => 'active', 'deprecated_since' => null, 'replaced_by' => null,
        ];
        $this->registry([$this->definition]);
        Queue::fake([DomainEventDeliveryJob::class, OutboxPublishedJob::class]);
        $this->freezeTime();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();
        OwnerRuntimeFixture::restore();
        Schema::dropIfExists('fixture_event_effects');
        parent::tearDown();
    }

    private function registry(array $events, array $previous = [], string $phase = 'P2'): EventRegistryReader
    {
        $registry = new EventRegistryReader(
            container: $this->app,
            documents: ['Platform' => ['phase' => $phase, 'events' => $events, 'handlers' => ['platform.first' => FirstConsumer::class, 'platform.second' => SecondConsumer::class]]],
            modules: [['name' => 'Platform', 'module_short' => 'platform']], previous: $previous,
        );
        // Scoped services and the relay capture the registry in their constructors.
        // Rebuild that graph whenever this fixture replaces the registry.
        $this->app->forgetScopedInstances();
        $this->app->forgetInstance(OutboxRelay::class);
        $this->app->instance(EventRegistry::class, $registry);

        return $registry;
    }

    private function event(array $payload = []): FixtureEvent
    {
        return new FixtureEvent(tenant: app(TenantContext::class), registry: app(EventRegistry::class), payload: $payload + ['entity_id' => (string) Str::uuid7(), 'reason' => 'created']);
    }

    private function publish(?string $school = null, array $payload = []): FixtureEvent
    {
        $operation = function () use ($payload): FixtureEvent {
            $event = $this->event(payload: $payload);
            DB::transaction(fn () => app(EventBus::class)->publish($event));

            return $event;
        };

        return $school === null ? app(TenantContext::class)->runFor(TenantKey::platform(), $operation)
            : app(TenantContext::class)->runFor(new TenantKey('school', $school), $operation);
    }

    private function school(): string
    {
        return (string) Str::uuid();
    }

    private function row(FixtureEvent $event): DomainEventOutbox
    {
        $operation = fn () => DomainEventOutbox::query()->findOrFail($event->eventId);

        return $event->schoolId === null ? app(TenantContext::class)->runFor(TenantKey::platform(), $operation)
            : app(TenantContext::class)->runFor(new TenantKey('school', $event->schoolId), $operation);
    }

    private function work(): void
    {
        // sweep already applies each consumer under its integration lease.
    }

    public function test_rollback_leaves_neither_domain_effect_nor_outbox_and_does_not_dispatch(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            try {
                DB::transaction(function (): void {
                    $event = $this->event();
                    DB::table('fixture_event_effects')->insert(['event_id' => $event->eventId, 'consumer' => 'producer']);
                    app(EventBus::class)->publish($event);
                    throw new RuntimeException('rollback');
                });
            } catch (RuntimeException) {
            }
            self::assertSame(0, DomainEventOutbox::query()->count());
            self::assertSame(0, DB::table('fixture_event_effects')->count());
            Queue::assertNothingPushed();
        });
    }

    public function test_crash_after_commit_without_callback_is_recovered_by_next_sweep_and_both_subscribers(): void
    {
        $event = $this->publish($this->school());
        Queue::assertNothingPushed();
        self::assertSame('pending', $this->row($event)->status);
        self::assertSame(2, app(OutboxRelay::class)->sweep());
        Queue::assertPushed(OutboxPublishedJob::class, 1);
        $this->work();
        self::assertSame(2, DB::table('fixture_event_effects')->count());
        self::assertSame(2, DB::table('carrier_inbox')->where('event_id', $event->eventId)->count());
        self::assertSame(['completed', 'completed'], array_column(OwnerRuntimeFixture::deliveries($event->eventId), 'state'));
        self::assertFalse(app(TenantContext::class)->isPlatform());
    }

    public function test_duplicate_delivery_is_processed_once_per_consumer(): void
    {
        $event = $this->publish();
        app(OutboxRelay::class)->sweep();
        $this->work();
        $this->work();
        self::assertSame(2, DB::table('fixture_event_effects')->count());
        self::assertSame(0, app(OutboxRelay::class)->sweep());
        self::assertSame(['completed', 'completed'], array_column(OwnerRuntimeFixture::deliveries($event->eventId), 'state'));
    }

    public function test_handler_failure_rolls_back_effect_with_independent_consumer_retries_and_dead_letter(): void
    {
        $this->app->instance(FirstConsumer::class, new FirstConsumer(fail: true));
        $event = $this->publish();
        app(OutboxRelay::class)->sweep();
        $delivery = OwnerRuntimeFixture::deliveries($event->eventId);
        self::assertSame(['pending', 'completed'], array_column($delivery, 'state'));
        self::assertSame(1, (int) $delivery[0]->attempts);
        self::assertSame(0, DB::table('carrier_inbox')->where('consumer_key', 'platform.first')->count());
        self::assertSame(1, DB::table('fixture_event_effects')->count());
        self::assertSame(0, app(OutboxRelay::class)->sweep());
        for ($attempt = 2; $attempt < FencedConsumer::MAX_ATTEMPTS; $attempt++) {
            OwnerRuntimeFixture::due($event->eventId);
            app(OutboxRelay::class)->sweep();
        }
        $delivery = OwnerRuntimeFixture::deliveries($event->eventId);
        self::assertSame(['pending', 'completed'], array_column($delivery, 'state'));
        self::assertSame(FencedConsumer::MAX_ATTEMPTS - 1, (int) $delivery[0]->attempts);
        OwnerRuntimeFixture::due($event->eventId);
        app(OutboxRelay::class)->sweep();
        $delivery = OwnerRuntimeFixture::deliveries($event->eventId);
        self::assertSame(['dead', 'completed'], array_column($delivery, 'state'));
        self::assertSame(FencedConsumer::MAX_ATTEMPTS, (int) $delivery[0]->attempts);
        self::assertSame(1, DB::table('fixture_event_effects')->count());
        self::assertStringNotContainsString('private-value', (string) $delivery[0]->last_error);
        self::assertSame(0, app(OutboxRelay::class)->sweep());
    }

    public function test_sensitive_field_is_masked_in_serialization_outbox_job_and_listener_log(): void
    {
        $entry = $this->definition;
        $entry['payload_fields'][] = ['name' => 'old_value', 'type' => 'enum', 'values' => [], 'sensitive' => true];
        $entry['payload_fields'][2]['values'] = ['••••••'];
        $this->registry([$entry]);
        Log::spy();
        $event = $this->publish(payload: ['old_value' => 'private-value']);
        self::assertStringNotContainsString('private-value', json_encode($event));
        self::assertSame('••••••', $this->row($event)->payload['old_value']);
        app(OutboxRelay::class)->sweep();
        foreach (Queue::pushed(DomainEventDeliveryJob::class) as $item) {
            self::assertStringNotContainsString('private-value', serialize($item));
        }
        $this->work();
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => $message === 'domain-event.processed'
            && $context['payload']['old_value'] === '••••••' && ! str_contains(json_encode($context), 'private-value'))->twice();
    }

    public function test_committed_delivery_and_stale_local_claim_do_not_duplicate_effect(): void
    {
        $event = $this->publish();
        $token = (string) Str::uuid7();
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DomainEventOutbox::query()->whereKey($event->eventId)->update([
            'status' => 'delivering', 'claimed_by' => $token, 'claimed_at' => now()->subSeconds(1000),
        ]));
        app(OutboxRelay::class)->deliver($event->eventId, $token, 'platform.first');
        self::assertSame(0, DB::table('fixture_event_effects')->count());
        app(OutboxRelay::class)->sweep();
        self::assertSame(2, DB::table('fixture_event_effects')->count());
        app(OutboxRelay::class)->deliver($event->eventId, $token, 'platform.first');
        self::assertSame(0, app(OutboxRelay::class)->sweep());
        self::assertSame(2, DB::table('fixture_event_effects')->count());
        self::assertSame(['completed', 'completed'], array_column(OwnerRuntimeFixture::deliveries($event->eventId), 'state'));
    }

    public function test_dlq_alert_acknowledge_and_replay_are_explicit_and_idempotent(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $row = DomainEventOutbox::factory()->create(['status' => 'dead', 'created_at' => now()->subMinutes(16)]);
            $dead = app(DeadLetterStore::class);
            Log::spy();
            self::assertSame(1, $dead->alertOverdue(15));
            Log::shouldHaveReceived('alert')->with('domain-event.dead-letter-overdue', ['count' => 1])->once();
            self::assertTrue($dead->acknowledge($row->id));
            self::assertFalse($dead->acknowledge($row->id));
            self::assertSame(0, $dead->alertOverdue(15));
            self::assertTrue($dead->replay($row->id));
            self::assertFalse($dead->replay($row->id));
            self::assertNull($row->fresh()->acknowledged_at);
            self::assertSame('pending', $row->fresh()->status);
            self::assertSame(0, $row->fresh()->attempts);
        });
    }

    public function test_outbox_and_inbox_models_factories_round_trip_uuid7_casts_and_tenancy(): void
    {
        $school = $this->school();
        $row = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => DomainEventOutbox::factory()->create(['payload' => ['entity_id' => (string) Str::uuid7()]]));
        self::assertSame('7', $row->id[14]);
        self::assertIsArray($row->payload);
        $inbox = DomainEventInbox::factory()->create(['event_id' => $row->id]);
        self::assertSame('7', $inbox->id[14]);
        self::assertSame($row->id, $inbox->fresh()->event_id);
        self::assertInstanceOf(\DateTimeImmutable::class, $inbox->processed_at);
        app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()), function () use ($row): void {
            self::assertNull(DomainEventOutbox::query()->find($row->id));
            self::assertSame(0, DomainEventOutbox::query()->whereKey($row->id)->update(['status' => 'dead']));
        });
    }

    public function test_publish_outside_transaction_or_without_context_is_rejected(): void
    {
        $this->expectException(LogicException::class);
        $this->event();
    }

    public function test_outbox_requires_producer_transaction(): void
    {
        $this->expectException(LogicException::class);
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(EventBus::class)->publish($this->event()));
    }

    public function test_registry_rejects_collisions_foreign_namespace_and_pii_and_accepts_versions(): void
    {
        foreach (['duplicate', 'foreign', 'pii'] as $case) {
            $entry = $this->definition;
            if ($case === 'foreign') {
                $entry['name'] = 'journal.fixture.created';
            }
            if ($case === 'pii') {
                $entry['payload_fields'][] = ['name' => 'email', 'type' => 'enum', 'values' => ['x']];
            }
            try {
                $this->registry($case === 'duplicate' ? [$entry, $entry] : [$entry]);
                self::fail('Негативный реестр должен быть RED: '.$case);
            } catch (LogicException) {
                self::assertTrue(true);
            }
        }
        $v2 = $this->definition;
        $v2['schema_version'] = 2;
        $v2['class'] = FixtureEventV2::class;
        self::assertCount(2, $this->registry([$this->definition, $v2])->all());
    }

    public function test_deprecation_forbids_new_subscribers_and_removed_delivery(): void
    {
        $entry = $this->definition;
        $entry['status'] = 'deprecated';
        $entry['deprecated_since'] = 'P2';
        $entry['replaced_by'] = 'platform.fixture.created:2';
        $entry['subscribers'] = ['platform.first'];
        $new = $entry;
        $new['subscribers'][] = 'platform.second';
        $this->expectException(LogicException::class);
        $this->registry(events: [$new], previous: [$entry]);
    }

    public function test_scheduler_and_repeat_command_sweeps_are_idempotent(): void
    {
        foreach ([1, 2] as $ignored) {
            $this->artisan('relay:sweep')->assertSuccessful();
            self::assertSame(0, app(OutboxRelay::class)->sweep());
        }
        $this->artisan('schedule:list')->expectsOutputToContain('relay:sweep')->assertExitCode(0);
    }

    public function test_deprecation_history_cannot_be_deleted_or_removed_without_one_wave(): void
    {
        $old = $this->definition;
        $old['status'] = 'deprecated';
        $old['deprecated_since'] = 'P2';
        $old['replaced_by'] = 'platform.fixture.created:2';
        $removed = $old;
        $removed['status'] = 'removed';
        $removed['subscribers'] = [];
        foreach ([[], [$removed]] as $new) {
            try {
                $this->registry(events: $new, previous: [$old], phase: 'P2');
                self::fail('Удаление истории или remove в той же волне должны быть RED.');
            } catch (LogicException) {
                self::assertTrue(true);
            }
        }
        self::assertCount(1, $this->registry(events: [$removed], previous: [$old], phase: 'P3')->all());
    }

    public function test_platform_subscriber_does_not_inherit_relay_cross_school_sql_access(): void
    {
        $this->app->instance(FirstConsumer::class, new FirstConsumer(steal: true));
        $event = $this->publish();
        $schoolEvent = $this->publish($this->school());
        app(OutboxRelay::class)->sweep();
        $this->work();
        self::assertSame('pending', $this->row($event)->status);
        self::assertSame('pending', $this->row($schoolEvent)->status);
        self::assertSame(0, DB::table('carrier_inbox')->where('consumer_key', 'platform.first')->count());
        self::assertSame(2, DB::table('fixture_event_effects')->count());
        self::assertFalse(app(TenantContext::class)->isPlatform());
    }

    public function test_failed_after_commit_wakeup_does_not_reapply_committed_database_effect(): void
    {
        $event = $this->publish();
        $this->app->instance(FirstConsumer::class, new FirstConsumer(failWakeup: true));
        app(OutboxRelay::class)->sweep();
        self::assertSame(2, DB::table('fixture_event_effects')->count());
        self::assertSame(2, DB::table('carrier_inbox')->count());
        self::assertSame(['completed', 'completed'], array_column(OwnerRuntimeFixture::deliveries($event->eventId), 'state'));
        self::assertSame(0, app(OutboxRelay::class)->sweep());
        self::assertSame(2, DB::table('fixture_event_effects')->count());
    }

    private function await(callable $ready, ?Process $process = null): void
    {
        $deadline = microtime(true) + 6;
        while (! $ready()) {
            if (microtime(true) >= $deadline) {
                $detail = $process === null ? '' : $process->getOutput()."\n".$process->getErrorOutput();
                self::fail('Concurrency barrier timeout '.$detail);
            }
            usleep(10000);
        }
    }

    public function test_two_real_connections_commit_one_inbox_effect_under_concurrent_delivery(): void
    {
        $id = (string) Str::uuid7();
        $directory = sys_get_temp_dir().'/edufy-p15-'.Str::random(12);
        mkdir($directory, 0700);
        $first = new Process([PHP_BINARY, __DIR__.'/concurrency-worker.php', 'first', $id, $directory], base_path(), ['DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'EDUFY_TEST_DB_OWNER' => getenv('DB_USERNAME')]);
        $second = new Process([PHP_BINARY, __DIR__.'/concurrency-worker.php', 'second', $id, $directory], base_path(), ['DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'EDUFY_TEST_DB_OWNER' => getenv('DB_USERNAME')]);
        try {
            $first->start();
            $this->await(fn () => is_file($directory.'/ready'), $first);
            $second->start();
            $this->await(fn () => DB::table('pg_stat_activity')->where('application_name', 'edufy-p15-second')->where('wait_event_type', 'Lock')->exists());
            file_put_contents($directory.'/release', '1');
            self::assertSame(0, $first->wait(), $first->getErrorOutput());
            self::assertSame(0, $second->wait(), $second->getErrorOutput());
            self::assertSame(1, DB::table('fixture_event_effects')->where('event_id', $id)->count());
            self::assertSame(1, DomainEventInbox::query()->where('event_id', $id)->count());
        } finally {
            file_put_contents($directory.'/release', '1');
            $first->stop();
            $second->stop();
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function test_relay_skips_a_row_locked_by_another_real_connection(): void
    {
        $first = $this->publish();
        $second = $this->publish();
        $directory = sys_get_temp_dir().'/edufy-p15-'.Str::random(12);
        mkdir($directory, 0700);
        $worker = new Process([PHP_BINARY, __DIR__.'/concurrency-worker.php', 'lock', $first->eventId, $directory], base_path(), ['DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'EDUFY_TEST_DB_OWNER' => getenv('DB_USERNAME')]);
        try {
            $worker->start();
            $this->await(fn () => is_file($directory.'/ready'), $worker);
            self::assertSame(2, app(OutboxRelay::class)->sweep());
            self::assertSame('pending', $this->row($first)->status);
            self::assertSame(['completed', 'completed'], array_column(OwnerRuntimeFixture::deliveries($second->eventId), 'state'));
            file_put_contents($directory.'/release', '1');
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertSame(2, app(OutboxRelay::class)->sweep());
        } finally {
            file_put_contents($directory.'/release', '1');
            $worker->stop();
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function test_machine_registry_contains_every_product_event(): void
    {
        try {
            $this->app->forgetInstance(EventRegistry::class);
            $registeredClasses = array_column(app(EventRegistry::class)->all(), 'class');
            $root = dirname(__DIR__, 3);
            $document = json_decode((string) file_get_contents($root.'/resources/events-registry.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['platform.settings.snapshot_changed:1', 'platform.settings.snapshot_changed:2'],
                array_map(static fn (array $entry): string => $entry['name'].':'.$entry['schema_version'], $document['events']));
            foreach (glob($root.'/src/Domain/Events/*.php') ?: [] as $file) {
                $source = file_get_contents($file);
                self::assertSame(1, preg_match('/namespace\s+([^;]+);/', $source, $namespace));
                $class = $namespace[1].'\\'.pathinfo($file, PATHINFO_FILENAME);
                self::assertContains($class, $registeredClasses, 'Незарегистрированное событие: '.$file);
            }
        } finally {
            $this->registry([$this->definition]);
        }
    }

    public function test_platform_scoped_event_carries_no_school_id_from_any_tenant(): void
    {
        $this->registry([$this->definition + ['scope' => 'platform']]);
        $school = (string) Str::uuid7();
        $event = app(TenantContext::class)->runFor(new TenantKey('school', $school), function (): FixtureEvent {
            $event = $this->event();
            DB::transaction(fn () => app(EventBus::class)->publish($event));

            return $event;
        });
        self::assertNull($event->schoolId);
        $person = app(TenantContext::class)->runFor(new TenantKey('person', (string) Str::uuid7()), fn (): FixtureEvent => $this->event());
        self::assertNull($person->schoolId);
        $row = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DomainEventOutbox::query()->whereKey($event->eventId)->first());
        self::assertNotNull($row);
        self::assertNull($row->school_id);
    }

    public function test_school_scoped_event_still_requires_school_id(): void
    {
        $school = (string) Str::uuid7();
        $event = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn (): FixtureEvent => $this->event());
        self::assertSame($school, $event->schoolId);
        $this->expectExceptionMessage('Контур не хранит school_id.');
        app(TenantContext::class)->runFor(new TenantKey('person', (string) Str::uuid7()), fn (): FixtureEvent => $this->event());
    }

    public function test_registry_rejects_unknown_event_scope(): void
    {
        $this->expectException(LogicException::class);
        $this->registry([$this->definition + ['scope' => 'everywhere']]);
    }

    public function test_cancellable_cannot_be_written_to_outbox(): void
    {
        $entry = $this->definition;
        $entry['name'] = PreActionEvent::name();
        $entry['class'] = PreActionEvent::class;
        $entry['cancellable'] = true;
        $entry['payload_fields'] = [];
        $entry['subscribers'] = [];
        $this->registry([$entry]);
        $this->expectException(LogicException::class);
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $event = new PreActionEvent(tenant: app(TenantContext::class), registry: app(EventRegistry::class), payload: []);
            DB::transaction(fn () => app(EventBus::class)->publish($event));
        });
    }
}

final class FixtureEvent extends DomainEvent
{
    public static function name(): string
    {
        return 'platform.fixture.created';
    }
}

final class FixtureEventV2 extends DomainEvent
{
    public static function name(): string
    {
        return 'platform.fixture.created';
    }

    public static function version(): int
    {
        return 2;
    }
}

final readonly class FirstConsumer
{
    public function __construct(private bool $fail = false, private bool $steal = false, private bool $failWakeup = false) {}

    public function handle(EventEnvelopeData $event): void
    {
        TenantKey::assertColumn(app(TenantContext::class), $event->schoolId);
        DB::table('fixture_event_effects')->insert(['event_id' => $event->eventId, 'consumer' => 'first']);
        if ($this->steal) {
            DB::table('domain_event_outbox')->delete();
        }
        if ($this->failWakeup) {
            DB::afterCommit(static fn () => throw new RuntimeException('wakeup unavailable'));
        }
        if ($this->fail) {
            throw new RuntimeException('private-value');
        }
    }
}

final readonly class SecondConsumer
{
    public function handle(EventEnvelopeData $event): void
    {
        TenantKey::assertColumn(app(TenantContext::class), $event->schoolId);
        DB::table('fixture_event_effects')->insert(['event_id' => $event->eventId, 'consumer' => 'second']);
    }
}

final class PreActionEvent extends DomainEvent implements Cancellable
{
    private bool $cancelled = false;

    public static function name(): string
    {
        return 'platform.fixture.requested';
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }
}
