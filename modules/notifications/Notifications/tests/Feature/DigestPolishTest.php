<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Notifications\Application\Categories\SynchronizeCategoryCatalog;
use Notifications\Application\Digest\DeterministicJitter;
use Notifications\Application\Digest\DigestJob;
use Notifications\Application\Notify;
use Notifications\Application\Ports\Identity\AccountReader;
use Notifications\Application\Ports\Platform\DataLifecycleRegistry;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Application\RecipientSettings;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationDeliveryData;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Notifications\Presentation\Console\SendDigestCommand;

final class DigestPolishTest extends ServiceTestCase
{
    use CommittedDatabase;

    private DigestJob $job;

    private Notify $bus;

    private DigestPolishAccounts $accounts;

    private DigestPolishDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        // Migrations create the notification partition for the current UTC month.
        $this->travelTo(CarbonImmutable::now('UTC')->day(14)->setTime(8, 0));
        app(SynchronizeCategoryCatalog::class)->synchronize();
        app(CategoryRegistry::class)->definition(NotificationCategory::Grades);
        // Only this isolated test opts into the closed legacy digest path; shipped approvals stay unchanged.
        $fixture = storage_path('digest-polish-app-'.bin2hex(random_bytes(5)));
        mkdir($fixture.'/bootstrap/catalog', 0o700, true);
        foreach (['modules.json', 'data-ownership.json', 'capabilities.json'] as $file) {
            copy(ServiceCatalog::path($file), $fixture.'/bootstrap/catalog/'.$file);
        }
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (['digest.prepare', 'digest.enqueue', 'digest.relay', 'settings.recipient', 'settings.channel', 'lifecycle.contexts'] as $capability) {
            $catalog['capabilities']['notifications.'.$capability] = ['available' => true, 'owner' => 'notifications'];
        }
        file_put_contents($fixture.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $this->app->setBasePath($fixture);
        $tenant = app(TenantContext::class);
        $settings = \Mockery::mock(SettingsPort::class);
        $settings->shouldReceive('resolve')->andReturnUsing(fn (string $key): mixed => match ($key) {
            'ntf.digest_mode' => 'daily_digest', 'ntf.digest_send_hour' => 8, 'ntf.digest_send_jitter_minutes' => 0,
            'ntf.digest_window_hours' => 24, 'ntf.channel_allowlist' => ['grades' => ['inapp']], default => null,
        });
        $preferences = \Mockery::mock(PreferenceResolver::class);
        $preferences->shouldReceive('resolve')->andReturn([NotificationChannel::InApp]);
        $recipient = new RecipientSettings(settings: $settings, tenant: $tenant);
        $allowlist = new ChannelAllowlist($settings);
        $this->accounts = new DigestPolishAccounts;
        $this->driver = new DigestPolishDriver;
        $this->bus = new Notify(preferences: $preferences, allowlist: $allowlist, tenant: $tenant,
            drivers: ['inapp' => $this->driver], accounts: $this->accounts, recipientSettings: $recipient);
        $schools = \Mockery::mock(LifecycleSchoolDirectory::class);
        $schools->shouldReceive('schoolIds')->andReturn([]);
        $lifecycle = \Mockery::mock(DataLifecycleRegistry::class);
        $lifecycle->shouldReceive('forEachContext')->andReturnUsing(fn (callable $operation) => $tenant->runFor(TenantKey::platform(), $operation));
        app()->instance(DataLifecycleRegistry::class, $lifecycle);
        $this->job = new DigestJob(new DeterministicJitter, $tenant, $this->bus, $preferences, $recipient, $this->accounts, $allowlist, $schools);
        app()->instance(DigestJob::class, $this->job);
    }

    protected function tearDown(): void
    {
        DB::purge('digest_polish_probe');
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    public function test_command_prepares_the_same_single_recipient_digest_and_relay_sends_once(): void
    {
        $recipient = (string) str()->uuid7();
        $source = $this->source($recipient);
        $this->artisan(SendDigestCommand::class)->expectsOutput('Prepared 1 notification digest(es).')->assertSuccessful();
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($recipient, $source): void {
            $digest = Notification::query()->where('type', 'notifications.digest')->sole();
            self::assertSame($recipient, $digest->notifiable_id);
            self::assertSame([$source->id], $digest->data['notification_ids']);
            self::assertTrue($source->refresh()->delivered_in_digest);
            $intent = NotificationDeliveryIntent::query()->sole();
            self::assertSame($recipient, $intent->recipient_id);
            self::assertSame(0, $intent->attempts);
        });
        self::assertSame(1, $this->bus->sweepDigestIntents());
        self::assertSame(0, $this->bus->sweepDigestIntents());
        self::assertCount(1, $this->driver->deliveries);
        self::assertSame($recipient, $this->driver->deliveries[0]->notification->recipientId);
        self::assertSame([$source->id], $this->driver->deliveries[0]->notification->payload['notification_ids']);
    }

    public function test_canonical_id_cannot_select_a_mailbox_outside_the_source_page(): void
    {
        $old = '01920000-0000-7000-8000-000000000000';
        $canonical = '01920000-0000-7000-8000-00000000ffff';
        $source = $this->source($old);
        // Canonical mailbox belongs to a later page and is refused by its own current owner read.
        for ($i = 1; $i <= 99; $i++) {
            $this->source('01920000-0000-7000-8000-'.sprintf('%012x', $i));
        }
        $this->source($canonical);
        $this->accounts->canonical = $canonical;
        self::assertSame(0, $this->job->run(now()->toDateTimeImmutable()));
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($source): void {
            self::assertFalse($source->refresh()->delivered_in_digest);
            self::assertSame(0, Notification::query()->where('type', 'notifications.digest')->count());
            self::assertSame(0, NotificationDeliveryIntent::query()->count());
        });
    }

    public function test_pending_parent_exclusion_keeps_the_full_partition_source_key(): void
    {
        $recipient = (string) str()->uuid7();
        $blocked = $this->source($recipient);
        $eligible = $this->source($recipient, $blocked->id, now()->subMinutes(30));
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($recipient, $blocked): void {
            NotificationDeliveryIntent::query()->create(['recipient_id' => $recipient, 'school_key' => 'platform', 'school_id' => null,
                'notification_id' => $blocked->id, 'notification_created_at' => $blocked->created_at,
                'channel' => 'inapp', 'window_starts_at' => now(), 'window_ends_at' => now(), 'due_at' => now()->addDay(),
                'kind' => 'parent', 'status' => 'pending', 'dedup_key' => hash('sha256', 'parent:'.$blocked->id)]);
        });
        self::assertSame(1, $this->job->run(now()->toDateTimeImmutable()));
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($blocked, $eligible): void {
            self::assertFalse(Notification::query()->where('id', $blocked->id)->where('created_at', $blocked->created_at)->sole()->delivered_in_digest);
            $digest = Notification::query()->where('type', 'notifications.digest')->sole();
            self::assertSame([['id' => $eligible->id, 'created_at' => $eligible->created_at->format(DATE_ATOM)]], $digest->data['notification_keys']);
        });
    }

    public function test_relay_obeys_a_competing_session_lock_and_keeps_it_during_driver_io(): void
    {
        $this->source((string) str()->uuid7());
        self::assertSame(1, $this->job->run(now()->toDateTimeImmutable()));
        $intent = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => NotificationDeliveryIntent::query()->sole());
        config(['database.connections.digest_polish_probe' => DB::connection()->getConfig()]);
        $probe = DB::connection('digest_polish_probe');
        $probe->select('SELECT pg_advisory_lock(hashtextextended(?, 5102))', [$intent->id]);
        try {
            self::assertSame(0, $this->bus->sweepDigestIntents());
            self::assertSame([], $this->driver->deliveries);
        } finally {
            $probe->select('SELECT pg_advisory_unlock(hashtextextended(?, 5102))', [$intent->id]);
        }
        $this->driver->duringDelivery = function () use ($probe, $intent): void {
            self::assertSame(0, DB::transactionLevel());
            self::assertFalse($probe->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 5102)) AS acquired', [$intent->id])->acquired);
        };
        self::assertSame(1, $this->bus->sweepDigestIntents());
        self::assertCount(1, $this->driver->deliveries);
        self::assertTrue($probe->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 5102)) AS acquired', [$intent->id])->acquired);
        $probe->select('SELECT pg_advisory_unlock(hashtextextended(?, 5102))', [$intent->id]);
    }

    private function source(string $recipient, ?string $id = null, mixed $createdAt = null): Notification
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), fn () => Notification::query()->create([
            'id' => $id ?? (string) str()->uuid7(), 'type' => 'grades', 'notifiable_type' => 'Identity\\Domain\\Models\\User',
            'notifiable_id' => $recipient, 'school_id' => null, 'category' => NotificationCategory::Grades,
            'data' => ['unchanged' => 'payload'], 'created_at' => $createdAt ?? now()->subHour(), 'updated_at' => now()->subHour(),
        ]));
    }
}

final class DigestPolishAccounts implements AccountReader
{
    public ?string $canonical = null;

    public function notificationRecipientIds(array $userIds): array
    {
        return $this->canonical === null ? $userIds : (in_array($this->canonical, $userIds, true) ? [] : [$this->canonical]);
    }
}

final class DigestPolishDriver implements ChannelDriver
{
    public array $deliveries = [];

    public ?\Closure $duringDelivery = null;

    public function channel(): NotificationChannel
    {
        return NotificationChannel::InApp;
    }

    public function deliver(NotificationDeliveryData $delivery): string
    {
        ($this->duringDelivery ?? static function (): void {})();
        $this->deliveries[] = $delivery;

        return 'ack:'.$delivery->deliveryKey;
    }
}
