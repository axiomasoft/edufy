<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\AiCoreServiceProvider;
use AiCore\Application\Crisis\ApplyCrisisInboxReceipt;
use AiCore\Application\Crisis\EscalateBreachedCrisisWatchdog;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Domain\Crisis\RuleBasedCrisisFloorDetector;
use AiCore\Domain\Events\CrisisDetected;
use AiCore\Domain\Events\NotificationsCrisisInboxDelivered;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Crisis\CrisisSlaMetrics;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pdo\Sqlite;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class CrisisSingleClockAndTransportF4Test extends TestCase
{
    private SQLiteConnection $db;

    private string $now = '2026-12-14 08:05:00';

    private Container $previous;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        new Application(dirname(__DIR__, 5).'/apps/ai');
        $pdo = new Sqlite('sqlite::memory:');
        $pdo->createFunction('now', fn () => $this->now);
        $this->db = new SQLiteConnection($pdo);
        $pdo->exec('CREATE TABLE ai_crisis_events (
            id TEXT PRIMARY KEY, student_id TEXT, notification_school_id TEXT, notification_source_event_id TEXT,
            notification_receipt_event_id TEXT, parent_notified_at TEXT, detected_at TEXT, sla_seconds INTEGER,
            receipt_received_at TEXT, provider_delivered_at TEXT, clock_anomaly INTEGER,
            escalation_deadline_at TEXT, fallback_escalated_at TEXT
        )');
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
    }

    public function test_creating_snapshots_unscoped_and_school_signals_and_preserves_explicit_sla(): void
    {
        $app = Container::getInstance();
        self::assertInstanceOf(Application::class, $app);
        $school = (string) Str::uuid7();
        $settings = $this->createMock(SettingsPort::class);
        $settings->expects(self::exactly(2))->method('resolve')
            ->with('ai.crisis_escalation_sla_minutes', ['school' => $school])->willReturn(7);
        $app->instance(CrisisSlaMetrics::class, new CrisisSlaMetrics($settings));
        $context = new TenantContextResolver;
        $app->instance(TenantContext::class, $context);
        $provider = new AiCoreServiceProvider($app);
        $previous = AiCrisisEvent::getEventDispatcher();
        $events = new Dispatcher($app);
        AiCrisisEvent::setEventDispatcher($events);
        try {
            (new ReflectionMethod($provider, 'registerCrisisSlaSnapshot'))->invoke($provider);
            $snapshot = static function (array $attributes) use ($events): int {
                $signal = new AiCrisisEvent($attributes);
                $events->until('eloquent.creating: '.AiCrisisEvent::class, $signal);

                return $signal->getAttribute('sla_seconds');
            };
            self::assertSame(300, $snapshot([]));
            self::assertSame(420, $snapshot(['notification_school_id' => $school]));
            self::assertSame(90, $snapshot(['notification_school_id' => $school, 'sla_seconds' => 90]));
            self::assertSame(420, $context->runFor(new TenantKey('school', $school), fn () => $snapshot([])));
            self::assertSame(300, $context->runFor(TenantKey::platform(), fn () => $snapshot([])));
        } finally {
            AiCrisisEvent::unsetEventDispatcher();
            if ($previous !== null) {
                AiCrisisEvent::setEventDispatcher($previous);
            }
        }
    }

    public function test_snapshot_uses_the_creation_setting_and_exact_seconds(): void
    {
        $settings = $this->createMock(SettingsPort::class);
        $settings->expects(self::once())->method('resolve')->with('ai.crisis_escalation_sla_minutes', ['school' => 's'])->willReturn(5);
        $metrics = new CrisisSlaMetrics($settings);
        $signal = new AiCrisisEvent;
        $signal->setDateFormat('Y-m-d H:i:s');
        $signal->setRawAttributes(['detected_at' => '2026-12-14 08:00:00', 'notification_receipt_event_id' => 'receipt']);
        $metrics->snapshot($signal, 's');
        self::assertSame(300, $signal->getAttribute('sla_seconds'));
        $changed = $this->createStub(SettingsPort::class);
        $changed->method('resolve')->willReturn(10);
        $later = new CrisisSlaMetrics($changed);
        $newSignal = new AiCrisisEvent;
        $later->snapshot($newSignal, 's');
        self::assertSame(600, $newSignal->getAttribute('sla_seconds'));
        $signal->setAttribute('receipt_received_at', '2026-12-14 08:05:00');
        self::assertFalse($later->isBreached($signal, 's'));
        $signal->setAttribute('receipt_received_at', '2026-12-14 08:05:01');
        self::assertTrue($later->isBreached($signal, 's'));
    }

    public function test_first_verified_receipt_uses_local_clock_and_flags_early_provider_time(): void
    {
        $school = (string) Str::uuid7();
        $tenant = $this->createStub(TenantContext::class);
        $tenant->method('key')->willReturn(new TenantKey('school', $school));
        $registry = $this->createStub(EventRegistry::class);
        $registry->method('definition')->willReturn(['scope' => 'school', 'status' => 'active', 'payload_fields' => []]);
        $payload = [
            'student_id' => (string) Str::uuid7(), 'crisis_event_id' => (string) Str::uuid7(),
            'source_event_id' => (string) Str::uuid7(), 'parent_recipient_ids' => [(string) Str::uuid7()],
            'channel' => 'inapp', 'inbox_recorded_at' => '2026-12-14T07:59:59.000000+00:00',
        ];
        $this->db->table('ai_crisis_events')->insert([
            'id' => $payload['crisis_event_id'], 'student_id' => $payload['student_id'],
            'notification_school_id' => $school, 'notification_source_event_id' => $payload['source_event_id'],
            'detected_at' => '2026-12-14T08:00:00.000000+00:00', 'sla_seconds' => 300,
        ]);
        $consumer = new ApplyCrisisInboxReceipt($tenant, $registry);
        $receipt = static fn () => new EventEnvelopeData((string) Str::uuid7(), NotificationsCrisisInboxDelivered::name(),
            1, new DateTimeImmutable, $school, ['type' => 'system', 'id' => null], $payload);
        $first = $receipt();
        $this->now = '2026-12-14T08:05:00.000000+00:00';
        $old = DB::getFacadeRoot();
        $resolver = AiCrisisEvent::getConnectionResolver();
        DB::swap($this->db);
        $connections = new ConnectionResolver(['ai' => $this->db]);
        $connections->setDefaultConnection('ai');
        AiCrisisEvent::setConnectionResolver($connections);
        try {
            $consumer->handle($first);
            $this->now = '2026-12-14T09:00:00.000000+00:00';
            $consumer->handle($receipt());
        } finally {
            DB::swap($old);
            AiCrisisEvent::unsetConnectionResolver();
            if ($resolver !== null) {
                AiCrisisEvent::setConnectionResolver($resolver);
            }
        }
        $row = $this->db->table('ai_crisis_events')->first();
        self::assertSame($first->eventId, $row->notification_receipt_event_id);
        self::assertSame('2026-12-14T08:05:00.000000+00:00', $row->receipt_received_at);
        self::assertSame($payload['inbox_recorded_at'], $row->provider_delivered_at);
        self::assertSame(1, $row->clock_anomaly);
    }

    public function test_watchdog_uses_lead_or_on_call_only_for_overdue_unreceipted_signals(): void
    {
        foreach (['private' => null, 'guardianless' => 's', 'at-limit' => 's', 'received' => 's'] as $id => $school) {
            $this->db->table('ai_crisis_events')->insert([
                'id' => $id, 'notification_school_id' => $school,
                'escalation_deadline_at' => $id === 'at-limit' ? $this->now : '2026-12-14 08:04:59',
                'receipt_received_at' => $id === 'received' ? $this->now : null,
            ]);
        }
        $sent = [];
        $send = static function ($to, $id) use (&$sent): void {
            $sent[] = [$to, $id];
        };
        $watchdog = new EscalateBreachedCrisisWatchdog;
        $watchdog->escalate($this->db, ['s' => 'lead@example.org'], 'oncall@example.org', $send);
        $watchdog->escalate($this->db, ['s' => 'lead@example.org'], 'oncall@example.org', $send);
        self::assertSame([['lead@example.org', 'guardianless'], ['oncall@example.org', 'private']], $sent);
    }

    public function test_f4_both_crisis_events_and_fallback_use_only_crisis_transport(): void
    {
        $app = Container::getInstance();
        self::assertInstanceOf(Application::class, $app);
        $app->instance('config', new Repository(['queue' => ['default' => 'chat']]));
        $app->register(QueueServiceProvider::class);
        $provider = new AiCoreServiceProvider($app);
        (new ReflectionMethod($provider, 'registerCrisisTransport'))->invoke($provider);
        $manager = $app->make('queue');
        self::assertSame('crisis', config('queue.connections.crisis.queue'));
        self::assertSame('chat', config('queue.default'));
        foreach ([CrisisDetected::class, NotificationsCrisisInboxDelivered::class, EscalateBreachedCrisisWatchdog::class] as $class) {
            $event = (new ReflectionClass($class))->newInstanceWithoutConstructor();
            self::assertSame('crisis', $manager->resolveQueueFromQueueRoute($event));
            self::assertSame('crisis', $manager->resolveConnectionFromQueueRoute($event));
        }
        $job = new EscalateBreachedCrisisWatchdog;
        self::assertSame('crisis', $job->queue);
        self::assertSame('crisis', $job->connection);
    }

    public function test_floor_works_without_a_model_or_provider(): void
    {
        $floor = new RuleBasedCrisisFloorDetector;
        self::assertTrue($floor->detect("Я НЕ ХОЧУ\nжить")->detected);
        self::assertTrue($floor->detect('I want to hurt myself')->detected);
        self::assertFalse($floor->detect('Can you help me with this lesson?')->detected);
    }
}
