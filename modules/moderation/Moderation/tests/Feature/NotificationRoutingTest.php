<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Contingent\Domain\Models\SchoolStaff;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\Notifications\NotificationCategory;
use Moderation\Application\Ports\Notifications\NotificationChannel;
use Moderation\Application\Processes\AppealProcess;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Models\Sanction;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventInbox;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\InboxDeduplicator;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class NotificationRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_complaint_sanction_and_appeal_route_once_to_their_authorized_audiences(): void
    {
        $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        $teacher = User::factory()->create();
        $adminA = User::factory()->create();
        $adminB = User::factory()->create();
        $reviewer = User::factory()->create();
        $unrelated = User::factory()->create();

        app(TenantContext::class)->runFor(new TenantKey('school', $schoolA->id), function () use ($adminA, $schoolA, $teacher): void {
            SchoolStaff::factory()->create(['school_id' => $schoolA->id, 'user_id' => $teacher->id, 'position' => 'teacher', 'is_active' => true]);
            SchoolStaff::factory()->create(['school_id' => $schoolA->id, 'user_id' => $adminA->id, 'position' => 'admin', 'is_active' => true]);
        });
        app(TenantContext::class)->runFor(new TenantKey('school', $schoolB->id), function () use ($adminB, $schoolB): void {
            SchoolStaff::factory()->create(['school_id' => $schoolB->id, 'user_id' => $adminB->id, 'position' => 'admin', 'is_active' => true]);
        });

        foreach ([$teacher, $adminA, $adminB, $reviewer, $unrelated] as $user) {
            foreach (NotificationChannel::cases() as $channel) {
                NotificationPreference::factory()->create([
                    'user_id' => $user->id,
                    'category' => NotificationCategory::Moderation,
                    'channel' => $channel,
                    'is_enabled' => $channel === NotificationChannel::InApp,
                ]);
            }
        }

        $this->app->instance(PlatformModerationReader::class, new class($reviewer->id) implements PlatformModerationReader
        {
            public function __construct(private string $reviewerId) {}

            public function canReviewClubVetting(string $userId): bool
            {
                return $userId === $this->reviewerId;
            }

            public function actorIdsForClubVetting(): array
            {
                return [$this->reviewerId];
            }
        });

        app(TenantContext::class)->runFor(new TenantKey('school', $schoolA->id), function () use ($adminA, $reviewer, $schoolA, $teacher, $unrelated): void {
            app(SchoolContextResolver::class)->runForSchool($adminA->id, $schoolA->id, function () use ($adminA, $reviewer, $schoolA, $teacher, $unrelated): void {
                $legacyAppeal = new EventEnvelopeData(
                    eventId: (string) Str::uuid7(),
                    name: 'moderation.appeal.resolved',
                    schemaVersion: 1,
                    occurredAt: now()->toDateTimeImmutable(),
                    schoolId: $schoolA->id,
                    actor: ['type' => 'system', 'id' => null],
                    payload: ['appeal_id' => (string) Str::uuid(), 'sanction_id' => (string) Str::uuid(), 'status' => 'upheld'],
                );
                self::assertTrue(app(InboxDeduplicator::class)->process(
                    $legacyAppeal,
                    'notify.route_event',
                    app(EventRegistry::class)->subscriber('notify.route_event'),
                ));
                self::assertSame(0, Notification::query()->count());

                $complaint = app(ComplaintProcess::class);
                $reportId = $complaint->report([
                    'school_id' => $schoolA->id,
                    'reportable_type' => 'users',
                    'reportable_id' => $teacher->id,
                    'reason' => 'other',
                ], $adminA->id);
                $this->consumeAndAssert('moderation.complaint.reported', [$adminA->id]);

                $complaint->fire('sanctions.take_in_review', $reportId, [], $adminA->id);
                $complaint->fire('sanctions.resolve_with_sanction', $reportId, [
                    'user_id' => $teacher->id,
                    'kind' => SanctionKind::TeachingSuspension->value,
                ], $adminA->id);
                $this->consumeAndAssert('moderation.sanction.issued', [$teacher->id]);

                $sanctionId = (string) Sanction::query()->where('report_id', $reportId)->value('id');
                $appeal = app(AppealProcess::class);
                $appealId = $appeal->submit(['sanction_id' => $sanctionId], $teacher->id);
                $appeal->fire('sanctions.appeal_take_in_review', $appealId, [], $reviewer->id);
                $appeal->fire('sanctions.appeal_uphold', $appealId, [], $reviewer->id);
                $this->consumeAndAssert('moderation.appeal.resolved', [$teacher->id], ['user_id' => $teacher->id]);
                self::assertSame(0, Notification::query()->whereIn('notifiable_id', [$reviewer->id, $unrelated->id])->count());
            });
        });

        app(TenantContext::class)->runFor(new TenantKey('school', $schoolB->id), fn () => self::assertSame(0, Notification::query()->count()));
    }

    /**
     * @param  list<string>  $expectedRecipients
     * @param  array<string, string>  $expectedPayload
     */
    private function consumeAndAssert(string $eventName, array $expectedRecipients, array $expectedPayload = []): void
    {
        $outbox = DomainEventOutbox::query()->where('name', $eventName)->sole();
        $event = new EventEnvelopeData(
            eventId: $outbox->id,
            name: $outbox->name,
            schemaVersion: $outbox->schema_version,
            occurredAt: $outbox->occurred_at,
            schoolId: $outbox->school_id,
            actor: ['type' => $outbox->actor_type, 'id' => $outbox->actor_id],
            payload: $outbox->payload,
        );
        $subscriber = app(EventRegistry::class)->subscriber('notify.route_event');
        $inbox = app(InboxDeduplicator::class);

        self::assertTrue($inbox->process($event, 'notify.route_event', $subscriber));
        self::assertFalse($inbox->process($event, 'notify.route_event', $subscriber));
        self::assertSame($expectedPayload, array_intersect_key($event->payload, $expectedPayload));

        $actualRecipients = Notification::query()
            ->get()
            ->filter(fn (Notification $notification): bool => ($notification->data['event_id'] ?? null) === $event->eventId)
            ->pluck('notifiable_id')
            ->sort()
            ->values()
            ->all();
        sort($expectedRecipients);

        self::assertSame($expectedRecipients, $actualRecipients);
        self::assertSame(1, DomainEventInbox::query()->where('event_id', $event->eventId)->where('consumer_key', 'notify.route_event')->count());
    }
}
