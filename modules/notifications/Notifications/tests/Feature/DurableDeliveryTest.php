<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\BehaviorNote;
use Journal\Domain\Models\MarkDispute;
use Journal\Tests\Feature\Marks\JournalFixture;
use Notifications\Application\Digest\DigestJob;
use Notifications\Application\Notify;
use Notifications\Application\Ports\Identity\AccountReader;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Application\Ports\School\ParentVisibility;
use Notifications\Application\RecipientSettings;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationData;
use Notifications\Contracts\NotificationDeliveryData;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Erasure\NotificationErasureHandler;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;
use Tests\TestCase;

final class DurableDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private TenantContext $tenant;

    private SettingsPort $settings;

    private School $school;

    private RecordingDeliveryDriver $driver;

    private NotificationBus $bus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-15 08:00:00', 'UTC'));
        $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        SetScopeLevel::query()->where('key', 'user')->update(['is_active' => true]);
        $this->tenant = app(TenantContext::class);
        $this->settings = app(SettingsPort::class);
        $this->school = School::factory()->create();
        $this->driver = new RecordingDeliveryDriver;
        $this->bus = new Notify(preferences: app(PreferenceResolver::class), allowlist: app(ChannelAllowlist::class),
            tenant: $this->tenant, audit: app(AuditPort::class), visibility: app(ParentVisibility::class),
            drivers: ['inapp' => $this->driver], accounts: app(AccountReader::class), recipientSettings: app(RecipientSettings::class));
        $this->app->instance(NotificationBus::class, $this->bus);
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $this->settings->put(key: 'ntf.digest_send_jitter_minutes', level: 'platform', scopeId: null, value: 0);
            $this->settings->put(key: 'ntf.channel_allowlist', level: 'platform', scopeId: null, value: array_fill_keys(array_column(NotificationCategory::cases(), 'value'), ['inapp']));
        });
    }

    private function recipient(bool $member = true): User
    {
        $user = User::factory()->create();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($user, $member): void {
            SchoolStaff::factory()->create(['school_id' => $this->school->id, 'user_id' => $user->id, 'is_active' => $member, 'fired_at' => $member ? null : now()]);
            if ($member) {
                $this->settings->put(key: 'ntf.digest_mode', level: 'user', scopeId: $user->id, value: 'daily_digest');
            }
        });

        return $user;
    }

    private function source(User $user, NotificationCategory $category = NotificationCategory::Grades, ?string $id = null): Notification
    {
        return Notification::query()->create(['id' => $id ?? (string) str()->uuid7(), 'type' => $category->value,
            'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => ['event_id' => (string) str()->uuid7()],
            'category' => $category, 'school_id' => $this->tenant->key()->storedId(), 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    }

    public function test_digest_enqueue_failure_rolls_back_intent_digest_and_full_partition_source_key(): void
    {
        $user = $this->recipient();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($user): void {
            $source = $this->source($user);
            $this->app->instance(NotificationBus::class, new class($this->bus) implements NotificationBus
            {
                public function __construct(private NotificationBus $inner) {}

                public function notify(string $recipientId, NotificationCategory|CategoryKey $category, array $payload, ?string $schoolId = null): NotificationData
                {
                    return $this->inner->notify($recipientId, $category, $payload, $schoolId);
                }

                public function enqueueDigest(string $recipientId, ?string $schoolId, string $notificationId, \DateTimeImmutable $notificationCreatedAt, \DateTimeImmutable $windowStartsAt, \DateTimeImmutable $windowEndsAt, array $channels): int
                {
                    $this->inner->enqueueDigest($recipientId, $schoolId, $notificationId, $notificationCreatedAt, $windowStartsAt, $windowEndsAt, $channels);
                    throw new \RuntimeException('Сбой после записи intent, до commit.');
                }

                public function sweepDigestIntents(int $limit = 100): int
                {
                    return 0;
                }

                public function deferParentNotification(string $parentId, string $schoolId, NotificationCategory|CategoryKey $category, array $payload, \DateTimeImmutable $dueAt, string $visibility, string $entityId): void {}
            });
            self::assertSame(0, app(DigestJob::class)->run(now()->toDateTimeImmutable()));
            self::assertSame(0, NotificationDeliveryIntent::query()->count());
            self::assertSame(0, Notification::query()->where('type', 'notifications.digest')->count());
            self::assertFalse($source->fresh()->delivered_in_digest);
            $this->app->instance(NotificationBus::class, $this->bus);
            self::assertSame(1, app(DigestJob::class)->run(now()->toDateTimeImmutable()));
            self::assertTrue($source->fresh()->delivered_in_digest);
            self::assertSame([], $this->driver->accepted);
        });
    }

    public function test_stale_claim_after_external_acceptance_reuses_key_and_acknowledges_once(): void
    {
        $user = $this->recipient();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($user): void {
            $this->source($user);
            self::assertSame(1, app(DigestJob::class)->run(now()->toDateTimeImmutable()));
            $intent = NotificationDeliveryIntent::query()->sole();
            $digest = Notification::query()->where('type', 'notifications.digest')->sole();
            $data = new NotificationData($digest->id, $digest->created_at->toDateTimeImmutable(), $user->id, $digest->category->value, $digest->data, $this->school->id, true);
            $this->driver->deliver(new NotificationDeliveryData($data, $intent->dedup_key));
            $intent->update(['status' => 'delivering', 'claimed_at' => now()->subMinutes(6), 'claim_token' => (string) str()->uuid7()]);
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame(0, $this->bus->sweepDigestIntents());
            self::assertCount(1, $this->driver->accepted);
            self::assertSame(2, $this->driver->calls);
            self::assertSame('delivered', $intent->fresh()->status);
            self::assertSame('ack:'.$intent->dedup_key, $intent->fresh()->driver_ack);
            self::assertSame(1, Notification::query()->where('type', 'notifications.digest')->count());
        });
        self::assertFalse($this->tenant->isPlatform());
        $this->expectException(\LogicException::class);
        $this->tenant->key()->storedId();
    }

    public function test_driver_failure_records_backoff_and_second_recipient_still_runs(): void
    {
        $user = $this->recipient();
        $second = $this->recipient();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($user, $second): void {
            $this->source($user);
            $this->source($second);
            self::assertSame(2, app(DigestJob::class)->run(now()->toDateTimeImmutable()));
            $this->driver->failures = 1;
            self::assertSame(2, $this->bus->sweepDigestIntents());
            $pending = NotificationDeliveryIntent::query()->where('status', 'pending')->sole();
            self::assertSame(1, $pending->attempts);
            self::assertEquals(now()->addSeconds(5), $pending->due_at);
            self::assertCount(1, $this->driver->accepted);
            self::assertSame(0, $this->bus->sweepDigestIntents());
            $this->travel(5)->seconds();
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertCount(2, $this->driver->accepted);
        });
    }

    public function test_erasure_and_historical_membership_with_real_settings_do_not_stop_other_recipients(): void
    {
        $erased = $this->recipient();
        $former = $this->recipient(false);
        $active = $this->recipient();
        $this->tenant->runFor(TenantKey::platform(), fn () => $this->settings->put(key: 'ntf.digest_mode', level: 'platform', scopeId: null, value: 'daily_digest'));
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($erased, $former, $active): void {
            foreach ([$erased, $former, $active] as $user) {
                $this->source($user);
            }
            app(NotificationErasureHandler::class)->erase($erased->id);
            $erased->delete();
            self::assertSame(2, app(DigestJob::class)->run(now()->toDateTimeImmutable()));
            self::assertSame(2, $this->bus->sweepDigestIntents());
            self::assertEqualsCanonicalizing([$former->id, $active->id], array_map(fn ($d) => $d->notification->recipientId, array_values($this->driver->accepted)));
            self::assertSame(0, NotificationDeliveryIntent::query()->where('recipient_id', $erased->id)->count());
        });
    }

    public function test_disabled_old_batch_does_not_starve_new_eligible_source_and_categories_use_their_own_preferences(): void
    {
        $user = $this->recipient();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($user): void {
            foreach (NotificationChannel::cases() as $channel) {
                NotificationPreference::query()->create(['user_id' => $user->id, 'category' => NotificationCategory::Grades, 'channel' => $channel, 'is_enabled' => false]);
            }
            for ($i = 0; $i < 205; $i++) {
                $this->source($user);
            }
            $this->travel(1)->seconds();
            $eligible = $this->source($user, NotificationCategory::Homework);
            $this->travelTo(CarbonImmutable::parse('2026-09-15 08:00:30', 'UTC'));
            self::assertSame(1, app(DigestJob::class)->run(now()->toDateTimeImmutable()));
            self::assertFalse(Notification::query()->where('category', NotificationCategory::Grades)->first()->delivered_in_digest);
            self::assertTrue($eligible->fresh()->delivered_in_digest);
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame([$eligible->id], array_values($this->driver->accepted)[0]->notification->payload['notification_ids']);
        });
    }

    public function test_platform_user_override_is_resolved_and_erasure_cancels_existing_intents(): void
    {
        $user = $this->recipient();
        $this->tenant->runFor(TenantKey::platform(), function () use ($user): void {
            $this->source($user);
            self::assertSame(1, app(DigestJob::class)->run(now()->toDateTimeImmutable()));
            app(NotificationErasureHandler::class)->erase($user->id);
            self::assertSame('abandoned', NotificationDeliveryIntent::query()->sole()->status);
            self::assertSame(0, $this->bus->sweepDigestIntents());
        });
        self::assertSame([], $this->driver->accepted);
    }

    public function test_parent_24h_intent_survives_early_relay_then_sends_once_with_historical_event_unchanged(): void
    {
        [$parent, $note, $event] = $this->parentFixture();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($parent, $note, $event): void {
            app(RouteDomainEventListener::class)->handle($event);
            app(RouteDomainEventListener::class)->handle($event);
            $intent = NotificationDeliveryIntent::query()->where('kind', 'parent')->sole();
            self::assertEquals($note->created_at->addHours(24), $intent->due_at);
            self::assertNull($intent->notification_id);
            self::assertSame(0, $this->bus->sweepDigestIntents());
            $this->travel(24)->hours();
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame(0, $this->bus->sweepDigestIntents());
            self::assertSame('delivered', $intent->fresh()->status);
            self::assertSame('2026-09-15T08:00:00+00:00', $event->occurredAt->format(DATE_ATOM));
            self::assertCount(1, array_filter($this->driver->accepted, fn ($d) => $d->notification->recipientId === $parent->id));
        });
    }

    public function test_current_hiding_or_lost_kinship_denies_parent_without_early_inbox_or_digest_leak(): void
    {
        [$parent, $note, $event] = $this->parentFixture();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($parent, $note, $event): void {
            app(RouteDomainEventListener::class)->handle($event);
            $note->update(['is_visible_to_parent' => false]);
            $this->travel(24)->hours();
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame(0, Notification::query()->where('notifiable_id', $parent->id)->count());
            $note->update(['is_visible_to_parent' => true]);
            ParentLink::query()->where('parent_id', $parent->id)->delete();
            $this->travel(5)->minutes();
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame(0, Notification::query()->where('notifiable_id', $parent->id)->count());
            self::assertSame('pending', NotificationDeliveryIntent::query()->where('kind', 'parent')->sole()->status);
            self::assertCount(0, array_filter($this->driver->accepted, fn ($d) => $d->notification->recipientId === $parent->id));
        });
    }

    public function test_legacy_parent_carrier_in_digest_keeps_current_policy_after_original_intent_completes(): void
    {
        [$parent, $note, $event] = $this->parentFixture();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($parent, $note, $event): void {
            $this->settings->put(key: 'ntf.digest_mode', level: 'user', scopeId: $parent->id, value: 'daily_digest');
            $source = Notification::query()->create(['type' => 'behavior', 'notifiable_type' => User::class, 'notifiable_id' => $parent->id,
                'data' => ['event_id' => $event->eventId], 'category' => NotificationCategory::Behavior, 'school_id' => $this->school->id,
                'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
            NotificationDeliveryIntent::query()->create(['recipient_id' => $parent->id, 'notification_id' => $source->id,
                'notification_created_at' => $source->created_at, 'school_id' => $this->school->id, 'school_key' => $this->school->id,
                'channel' => 'inapp', 'window_starts_at' => now(), 'window_ends_at' => now(), 'due_at' => now(), 'status' => 'digested',
                'kind' => 'parent', 'dedup_key' => hash('sha256', 'legacy:'.$source->id), 'parent_visibility' => 'behavior', 'visibility_entity_id' => $note->id]);
            self::assertSame(1, app(DigestJob::class)->run(now()->toDateTimeImmutable()));
            $digest = Notification::query()->where('type', 'notifications.digest')->sole();
            $data = $digest->data;
            unset($data['notification_keys']);
            $digest->update(['data' => $data]);
            $note->update(['is_visible_to_parent' => false]);
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame([], $this->driver->accepted);
            self::assertSame('pending', NotificationDeliveryIntent::query()->where('kind', 'digest')->sole()->status);
        });
    }

    public function test_legacy_parent_migration_and_same_event_replay_preserve_one_delivery_key(): void
    {
        [$parent, $note, $event] = $this->parentFixture();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($parent, $note, $event): void {
            $source = Notification::query()->create(['type' => 'behavior', 'notifiable_type' => User::class, 'notifiable_id' => $parent->id,
                'data' => ['event_id' => $event->eventId], 'category' => NotificationCategory::Behavior, 'school_id' => $this->school->id]);
            $intent = NotificationDeliveryIntent::query()->create(['recipient_id' => $parent->id, 'notification_id' => $source->id,
                'notification_created_at' => $source->created_at, 'school_id' => $this->school->id, 'school_key' => $this->school->id,
                'channel' => 'inapp', 'window_starts_at' => now()->addDay(), 'window_ends_at' => now()->addDay(), 'due_at' => now()->addDay(),
                'status' => 'pending', 'kind' => 'parent', 'dedup_key' => hash('sha256', 'legacy:'.$source->id),
                'parent_visibility' => 'behavior', 'visibility_entity_id' => $note->id]);
            $migration = require base_path('modules/notifications/Notifications/database/migrations/2026_09_15_140000_harden_notification_delivery_intents.php');
            $migration->down();
            $migration->up();
            $key = hash('sha256', implode(':', ['parent', $parent->id, $this->school->id, $event->eventId, 'behavior', $note->id, 'inapp']));
            self::assertSame($key, $intent->fresh()->dedup_key);
            app(RouteDomainEventListener::class)->handle($event);
            self::assertSame(1, NotificationDeliveryIntent::query()->count());
            $this->travel(24)->hours();
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame(0, $this->bus->sweepDigestIntents());
            self::assertCount(1, $this->driver->accepted);
            self::assertSame('ack:'.$key, $intent->fresh()->driver_ack);
            self::assertSame($source->id, $intent->fresh()->notification_id);
        });
    }

    public function test_legacy_prepared_digest_rechecks_category_channel_before_delivery(): void
    {
        $user = $this->recipient();
        $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($user): void {
            $source = $this->source($user);
            self::assertSame(1, app(DigestJob::class)->run(now()->toDateTimeImmutable()));
            $digest = Notification::query()->where('type', 'notifications.digest')->sole();
            $data = $digest->data;
            unset($data['notification_keys']);
            $digest->update(['data' => $data]);
            NotificationPreference::query()->create(['user_id' => $user->id, 'category' => NotificationCategory::Grades,
                'channel' => NotificationChannel::InApp, 'is_enabled' => false]);
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame([], $this->driver->accepted);
            NotificationPreference::query()->where('user_id', $user->id)->delete();
            $this->travel(5)->minutes();
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame([$source->id], array_values($this->driver->accepted)[0]->notification->payload['notification_ids']);
            self::assertSame($source->created_at->format(DATE_ATOM), array_values($this->driver->accepted)[0]->notification->payload['notification_keys'][0]['created_at']);
        });
    }

    public function test_parent_mark_dispute_at_send_time_keeps_the_notification_unavailable(): void
    {
        $f = JournalFixture::make();
        $this->tenant->runFor(new TenantKey('school', $f['school']->id), function () use ($f): void {
            $this->settings->put(key: 'jrn.parent_sees_marks_delay_hours', level: 'school', scopeId: $f['school']->id, value: 24);
            $this->settings->put(key: 'jrn.dispute_hides_mark_pending_review', level: 'school', scopeId: $f['school']->id, value: true);
            $this->settings->put(key: 'ntf.digest_mode', level: 'user', scopeId: $f['student']->id, value: 'daily_digest');
            $mark = app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id);
            $event = new EventEnvelopeData((string) str()->uuid7(), 'journal.mark.published', 1, now()->toDateTimeImmutable(), $f['school']->id,
                ['type' => 'system', 'id' => null], ['student_id' => $f['student']->id, 'mark_id' => $mark->id]);
            app(RouteDomainEventListener::class)->handle($event);
            MarkDispute::factory()->create(['school_id' => $f['school']->id, 'mark_id' => $mark->id, 'raised_by' => $f['parent']->id, 'status' => 'open']);
            $this->travel(24)->hours();
            self::assertSame(1, $this->bus->sweepDigestIntents());
            self::assertSame(0, Notification::query()->where('notifiable_id', $f['parent']->id)->count());
            self::assertSame([], $this->driver->accepted);
        });
    }

    private function parentFixture(): array
    {
        $parent = User::factory()->create();
        $student = $this->recipient();
        ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

        return $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($parent, $student): array {
            SchoolEnrollment::factory()->create(['school_id' => $this->school->id, 'student_id' => $student->id]);
            $this->settings->put(key: 'jrn.parent_sees_behavior_delay_hours', level: 'school', scopeId: $this->school->id, value: 24);
            $this->settings->put(key: 'ntf.digest_mode', level: 'user', scopeId: $parent->id, value: 'realtime');
            $note = BehaviorNote::factory()->create(['school_id' => $this->school->id, 'student_id' => $student->id, 'is_visible_to_parent' => true]);
            $event = new EventEnvelopeData((string) str()->uuid7(), 'journal.behavior.recorded', 1, now()->toDateTimeImmutable(), $this->school->id, ['type' => 'system', 'id' => null], ['student_id' => $student->id, 'note_id' => $note->id]);

            return [$parent, $note, $event];
        });
    }
}

final class RecordingDeliveryDriver implements ChannelDriver
{
    /** @var array<string, NotificationDeliveryData> */
    public array $accepted = [];

    public int $calls = 0;

    public int $failures = 0;

    public function channel(): NotificationChannel
    {
        return NotificationChannel::InApp;
    }

    public function deliver(NotificationDeliveryData $delivery): string
    {
        if (DB::transactionLevel() > 1) {
            throw new \LogicException('Сеть внутри продуктовой транзакции.');
        }
        $this->calls++;
        if ($this->failures-- > 0) {
            throw new \RuntimeException('Временный сбой драйвера.');
        }
        $this->accepted[$delivery->deliveryKey] ??= $delivery;

        return 'ack:'.$delivery->deliveryKey;
    }
}
