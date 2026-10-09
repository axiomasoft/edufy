<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature\Routing;

use Contingent\Domain\Events\TransferCompleted;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Notifications\Application\Notify;
use Notifications\Application\Ports\School\TransferNotifier;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationProducer;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Notifications\Infrastructure\TransferNotifier as NotificationsTransferNotifier;
use Platform\Domain\Models\DomainEventInbox;
use Platform\Infrastructure\Outbox\InboxDeduplicator;
use RuntimeException;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class TransferConsumerContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Direct adapter calls below represent the Contingent producer, explicitly.
        $this->app->instance(NotificationProducer::class, new class implements NotificationProducer
        {
            public function module(): string
            {
                return 'contingent';
            }
        });
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();

        parent::tearDown();
    }

    public function test_production_binding_writes_only_valid_recipients_in_the_requested_school(): void
    {
        $schoolB = School::factory()->create();
        $schoolC = School::factory()->create();
        $recipient = User::factory()->create();
        $this->enableInAppOnly(user: $recipient);
        $missingRecipient = (string) Str::uuid7();
        $baselineCAttributes = app(TenantContext::class)->runForSchool(
            schoolId: $schoolC->id,
            operation: function () use ($recipient, $schoolC): array {
                Notification::factory()->create([
                    'notifiable_id' => $recipient->id,
                    'school_id' => $schoolC->id,
                    'data' => ['marker' => 'school-c'],
                ]);

                return Notification::query()->sole()->getRawOriginal();
            },
        );

        app(TenantContext::class)->runForSchool(schoolId: $schoolB->id, operation: function () use ($schoolB, $recipient, $missingRecipient): void {
            $port = app(TransferNotifier::class);

            self::assertInstanceOf(NotificationsTransferNotifier::class, $port);
            self::assertInstanceOf(Notify::class, app(NotificationBus::class));

            $port->notifyRecipients(
                userIds: [$recipient->id, $missingRecipient],
                payload: ['transfer_id' => (string) Str::uuid7(), 'edge' => 'transfer.complete'],
                schoolId: $schoolB->id,
            );

            $notification = Notification::query()->sole();
            self::assertSame($recipient->id, $notification->notifiable_id);
            self::assertSame($schoolB->id, $notification->school_id);
            self::assertSame(NotificationCategory::Enrollment, $notification->category);
            self::assertSame('transfer.complete', $notification->data['edge']);
            self::assertSame(0, NotificationDeliveryIntent::query()->count());
        });

        app(TenantContext::class)->runForSchool(
            schoolId: $schoolC->id,
            operation: fn () => self::assertSame($baselineCAttributes, Notification::query()->sole()->getRawOriginal()),
        );
    }

    public function test_foreign_school_scope_is_rejected_without_rows(): void
    {
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        $recipient = User::factory()->create();
        $this->enableInAppOnly(user: $recipient);

        app(TenantContext::class)->runForSchool(schoolId: $schoolA->id, operation: function () use ($schoolB, $recipient): void {
            self::assertThrows(
                fn () => app(TransferNotifier::class)->notifyRecipients(
                    userIds: [$recipient->id],
                    payload: ['transfer_id' => (string) Str::uuid7(), 'edge' => 'transfer.complete'],
                    schoolId: $schoolB->id,
                ),
                LogicException::class,
            );
            self::assertSame(0, Notification::query()->count());
            self::assertSame(0, NotificationDeliveryIntent::query()->count());
        });

        app(TenantContext::class)->runForSchool(
            schoolId: $schoolB->id,
            operation: fn () => self::assertSame(0, Notification::query()->count()),
        );
    }

    public function test_empty_and_unavailable_recipients_are_no_effect_successes(): void
    {
        $schoolB = School::factory()->create();

        app(TenantContext::class)->runForSchool(schoolId: $schoolB->id, operation: function () use ($schoolB): void {
            $port = app(TransferNotifier::class);
            $payload = ['transfer_id' => (string) Str::uuid7(), 'edge' => 'transfer.complete'];

            $port->notifyRecipients(userIds: [], payload: $payload, schoolId: $schoolB->id);
            $port->notifyRecipients(userIds: [(string) Str::uuid7()], payload: $payload, schoolId: $schoolB->id);

            self::assertSame(0, Notification::query()->count());
            self::assertSame(0, NotificationDeliveryIntent::query()->count());
        });
    }

    public function test_transfer_notification_rows_share_the_callers_rollback_boundary(): void
    {
        $schoolB = School::factory()->create();
        $recipient = User::factory()->create();
        $this->enableInAppOnly(user: $recipient);

        app(TenantContext::class)->runForSchool(schoolId: $schoolB->id, operation: function () use ($schoolB, $recipient): void {
            try {
                DB::transaction(function () use ($schoolB, $recipient): never {
                    app(TransferNotifier::class)->notifyRecipients(
                        userIds: [$recipient->id],
                        payload: ['transfer_id' => (string) Str::uuid7(), 'edge' => 'transfer.complete'],
                        schoolId: $schoolB->id,
                    );
                    self::assertSame(1, Notification::query()->count());

                    throw new RuntimeException('rollback-sentinel');
                });
            } catch (RuntimeException $error) {
                self::assertSame('rollback-sentinel', $error->getMessage());
            }

            self::assertSame(0, Notification::query()->count());
            self::assertSame(0, NotificationDeliveryIntent::query()->count());
        });
    }

    public function test_real_completed_event_subscriber_processes_once_and_preserves_school_c(): void
    {
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        $schoolC = School::factory()->create();
        $student = User::factory()->create();
        $actor = User::factory()->create();
        $this->enableInAppOnly(user: $student);
        $baselineCAttributes = app(TenantContext::class)->runForSchool(
            schoolId: $schoolC->id,
            operation: function () use ($student, $schoolC): array {
                Notification::factory()->create([
                    'notifiable_id' => $student->id,
                    'school_id' => $schoolC->id,
                    'data' => ['marker' => 'school-c'],
                ]);

                return Notification::query()->sole()->getRawOriginal();
            },
        );

        app(TenantContext::class)->runForSchool(schoolId: $schoolB->id, operation: function () use ($schoolA, $schoolB, $student, $actor): void {
            $domainEvent = new TransferCompleted(
                tenant: app(TenantContext::class),
                registry: app(EventRegistry::class),
                payload: [
                    'student_id' => $student->id,
                    'transfer_id' => (string) Str::uuid7(),
                    'from_school_id' => $schoolA->id,
                    'to_school_id' => $schoolB->id,
                ],
                actor: ['type' => 'user', 'id' => $actor->id],
            );
            $serialized = $domainEvent->jsonSerialize();
            $event = new EventEnvelopeData(
                eventId: $domainEvent->eventId,
                name: TransferCompleted::name(),
                schemaVersion: $domainEvent->schemaVersion,
                occurredAt: $domainEvent->occurredAt,
                schoolId: $domainEvent->schoolId,
                actor: $domainEvent->actor,
                payload: $serialized['payload'],
            );
            $subscriber = app(EventRegistry::class)->subscriber(consumerKey: 'notify.route_event');

            self::assertIsArray($subscriber);
            self::assertInstanceOf(RouteDomainEventListener::class, $subscriber[0]);
            self::assertSame('handle', $subscriber[1]);
            self::assertSame($schoolB->id, $event->schoolId);
            self::assertSame(['type' => 'user', 'id' => $actor->id], $event->actor);

            $inbox = app(InboxDeduplicator::class);
            self::assertTrue($inbox->process(event: $event, consumerKey: 'notify.route_event', handler: $subscriber));
            self::assertFalse($inbox->process(event: $event, consumerKey: 'notify.route_event', handler: $subscriber));

            $notification = Notification::query()->sole();
            self::assertSame($student->id, $notification->notifiable_id);
            self::assertSame($schoolB->id, $notification->school_id);
            self::assertSame(NotificationCategory::Enrollment, $notification->category);
            self::assertSame([
                'event_id' => $event->eventId,
                'event_name' => 'contingent.transfer.completed',
            ], $notification->data);
            self::assertSame(1, DomainEventInbox::query()
                ->where('event_id', $event->eventId)
                ->where('consumer_key', 'notify.route_event')
                ->count());
            self::assertSame(0, NotificationDeliveryIntent::query()->count());
        });

        app(TenantContext::class)->runForSchool(
            schoolId: $schoolC->id,
            operation: fn () => self::assertSame($baselineCAttributes, Notification::query()->sole()->getRawOriginal()),
        );
    }

    private function enableInAppOnly(User $user): void
    {
        foreach (NotificationChannel::cases() as $channel) {
            NotificationPreference::factory()->create([
                'user_id' => $user->id,
                'category' => NotificationCategory::Enrollment,
                'channel' => $channel,
                'is_enabled' => $channel === NotificationChannel::InApp,
            ]);
        }
    }
}
