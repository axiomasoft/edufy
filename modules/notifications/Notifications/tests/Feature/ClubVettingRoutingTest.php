<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Clubs\Contracts\ClubVettingProcess;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaffVerification;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\PlatformModerationReader;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use Mockery;
use Notifications\Application\Ports\Academy\ClubVettingAudienceReader;
use Notifications\Application\Ports\Identity\ParentRelationshipReader;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Application\Routing\ResolveRecipients;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationData;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use PHPUnit\Framework\Attributes\DataProvider;
use Platform\Domain\Models\DomainEventInbox;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\DomainEventDeliveryJob;
use Platform\Infrastructure\Outbox\InboxDeduplicator;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class ClubVettingRoutingTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, ?string, bool}> */
    public static function schoolAudiences(): array
    {
        return [
            'submitted includes reviewer' => ['submitted', null, true],
            'prescreen candidate only' => ['prescreen', null, false],
            'hold candidate only' => ['prescreen_hold', null, false],
            'human review includes reviewer' => ['in_review', null, true],
            'changes candidate only' => ['changes_requested', null, false],
            'approved includes school reviewer' => ['approved', 'approved', true],
            'reject candidate only' => ['rejected', 'rejected', false],
            'revoke includes reviewer' => ['rejected', 'revoked', true],
            'withdraw candidate only' => ['withdrawn', 'withdrawn', false],
        ];
    }

    #[DataProvider('schoolAudiences')]
    public function test_school_event_routes_actual_candidate_and_reviewers_without_parents(string $status, ?string $kind, bool $includeReviewer): void
    {
        $fixture = $this->schoolFixture();
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']), function () use ($fixture, $status, $kind, $includeReviewer): void {
            $event = $this->envelope($fixture, $status, $kind);
            $routing = app(EventRoutingRegistry::class)->routeFor(eventName: $event->name);
            self::assertSame(['category' => 'clubs', 'audience' => 'club_vetting'], $routing);
            $recipients = app(ResolveRecipients::class);
            $ids = $recipients->resolve(event: $event, route: $routing);
            self::assertEqualsCanonicalizing($includeReviewer ? [$fixture['candidate'], $fixture['reviewer']] : [$fixture['candidate']], $ids);
            self::assertSame([], $recipients->potentialParentIds(event: $event, route: $routing));
            self::assertNotContains($fixture['parent'], $ids);
        });
    }

    public function test_external_default_moderator_is_denied_and_configured_owner_port_supplies_only_authorized_ids(): void
    {
        $candidate = User::factory()->create()->id;
        $moderator = User::factory()->create()->id;
        $other = User::factory()->create()->id;
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($candidate, $moderator, $other): void {
            $club = Club::factory()->create();
            $id = app(ClubVettingProcess::class)->submit(payload: ['club_id' => $club->id, 'user_id' => $candidate], actorId: $candidate);
            $verification = ClubStaffVerification::query()->findOrFail($id);
            $fixture = ['school' => null, 'club' => $club->id, 'candidate' => $candidate, 'verification' => $id, 'staff' => $verification->club_staff_id];
            $event = $this->envelope($fixture, 'submitted');
            $route = app(EventRoutingRegistry::class)->routeFor(eventName: $event->name);
            $default = app(PlatformModerationReader::class);
            self::assertFalse($default->canReviewClubVetting(userId: $moderator));
            self::assertSame([], $default->actorIdsForClubVetting());
            self::assertSame([$candidate], app(ResolveRecipients::class)->resolve(event: $event, route: $route));

            $this->app->instance(PlatformModerationReader::class, new class($moderator, $other) implements PlatformModerationReader
            {
                public function __construct(private string $moderator, private string $other) {}

                public function canReviewClubVetting(string $userId): bool
                {
                    return $userId === $this->moderator;
                }

                public function actorIdsForClubVetting(): array
                {
                    return [$this->moderator, $this->moderator, $this->other];
                }
            });
            // Re-resolve the graph after changing a scoped provider: cached services
            // must not make this synthetic provider appear to be production-ready.
            $this->app->forgetInstance(ClubVettingAudienceReader::class);
            $this->app->forgetInstance(ResolveRecipients::class);
            self::assertEqualsCanonicalizing([$candidate, $moderator], app(ResolveRecipients::class)->resolve(event: $event, route: $route));
            $approved = $this->envelope($fixture, 'approved', 'approved');
            self::assertSame([$candidate], app(ResolveRecipients::class)->resolve(event: $approved, route: $route));
            $revoked = $this->envelope($fixture, 'rejected', 'revoked');
            self::assertEqualsCanonicalizing([$candidate, $moderator], app(ResolveRecipients::class)->resolve(event: $revoked, route: $route));
        });
    }

    /** @return array<string, array{string, ?string}> */
    public static function invalidResolutions(): array
    {
        return ['reject cannot omit kind' => ['rejected', null], 'approved cannot mean revoked' => ['approved', 'revoked'], 'withdrawn cannot mean rejected' => ['withdrawn', 'rejected'], 'nonterminal cannot carry resolution' => ['in_review', 'approved'], 'unknown status' => ['invented', null]];
    }

    #[DataProvider('invalidResolutions')]
    public function test_invalid_status_resolution_pair_is_rejected(string $status, ?string $kind): void
    {
        $fixture = $this->schoolFixture();
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']), function () use ($fixture, $status, $kind): void {
            $this->expectException(LogicException::class);
            $event = $this->envelope($fixture, $status, $kind);
            app(ResolveRecipients::class)->resolve(event: $event, route: ['category' => 'clubs', 'audience' => 'club_vetting']);
        });
    }

    public function test_owner_outbox_has_safe_ids_and_real_listener_inbox_duplicate_delivers_once(): void
    {
        Queue::fake([DomainEventDeliveryJob::class]);
        $fixture = $this->schoolFixture();
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']), function () use ($fixture): void {
            $row = DomainEventOutbox::query()->get()->sole(fn ($event): bool => $event->payload['verification_id'] === $fixture['verification']);
            self::assertSame('pending', $row->status);
            self::assertSame('clubs.staff_verification.updated', $row->name);
            self::assertSame(1, $row->schema_version);
            self::assertEqualsCanonicalizing(['user_id', 'club_id', 'club_staff_id', 'verification_id', 'status'], array_keys($row->payload));
            self::assertSame($fixture['candidate'], $row->payload['user_id']);
            foreach (['user_id', 'club_id', 'club_staff_id', 'verification_id'] as $field) {
                self::assertTrue(Str::isUuid($row->payload[$field]));
            }
            self::assertStringNotContainsString('private material', json_encode($row->payload, JSON_THROW_ON_ERROR));
            self::assertSame(0, Notification::query()->count());
            Queue::assertNothingPushed();
            $event = new EventEnvelopeData(eventId: $row->id, name: $row->name, schemaVersion: $row->schema_version, occurredAt: $row->occurred_at->toDateTimeImmutable(), schoolId: $row->school_id, actor: ['type' => $row->actor_type, 'id' => $row->actor_id], payload: $row->payload);
            $bus = Mockery::mock(NotificationBus::class);
            $bus->shouldNotReceive('deferParentNotification');
            $bus->shouldReceive('notify')->twice()->andReturnUsing(function (string $recipientId, NotificationCategory|CategoryKey $category, array $payload, ?string $schoolId) use ($event): NotificationData {
                self::assertSame('clubs', $category->value);
                self::assertSame(['event_id' => $event->eventId, 'event_name' => $event->name], $payload);
                self::assertSame($event->schoolId, $schoolId);

                $notification = Notification::query()->create(['type' => $category->value, 'notifiable_type' => User::class, 'notifiable_id' => $recipientId, 'data' => $payload, 'category' => $category, 'school_id' => $schoolId]);

                return new NotificationData(id: $notification->id, createdAt: $notification->created_at->toDateTimeImmutable(), recipientId: $recipientId, category: $category->value, payload: $payload, schoolId: $schoolId);
            });
            $this->app->instance(NotificationBus::class, $bus);
            $this->app->forgetInstance(RouteDomainEventListener::class);
            $handler = app(EventRegistry::class)->subscriber(consumerKey: 'notify.route_event');
            $inbox = app(InboxDeduplicator::class);
            self::assertTrue($inbox->process(event: $event, consumerKey: 'notify.route_event', handler: $handler));
            self::assertFalse($inbox->process(event: $event, consumerKey: 'notify.route_event', handler: $handler));
            self::assertSame(2, Notification::query()->count());
            self::assertEqualsCanonicalizing([$fixture['candidate'], $fixture['reviewer']], Notification::query()->pluck('notifiable_id')->all());
            self::assertSame(1, DomainEventInbox::query()->where('event_id', $event->eventId)->where('consumer_key', 'notify.route_event')->count());
        });
    }

    /** @return array{school: string, club: string, candidate: string, reviewer: string, parent: string, verification: string, staff: string} */
    private function schoolFixture(): array
    {
        $school = School::factory()->create()->id;
        $candidate = User::factory()->create()->id;
        $reviewer = User::factory()->create()->id;
        $parent = User::factory()->create()->id;
        $parents = Mockery::mock(ParentRelationshipReader::class);
        $parents->shouldNotReceive('parentsForStudents');
        $parents->shouldReceive('studentIdsForParent')->andReturn([]);
        $this->app->instance(ParentRelationshipReader::class, $parents);

        return app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $candidate, $reviewer, $parent): array {
            SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $reviewer, 'position' => 'admin', 'is_active' => true]);
            $club = Club::factory()->create(['school_id' => $school])->id;
            $verification = app(ClubVettingProcess::class)->submit(payload: ['club_id' => $club, 'user_id' => $candidate, 'documents' => ['profile' => 'private material']], actorId: $candidate);
            $staff = ClubStaffVerification::query()->findOrFail($verification)->club_staff_id;

            return compact('school', 'club', 'candidate', 'reviewer', 'parent', 'verification', 'staff');
        });
    }

    private function envelope(array $fixture, string $status, ?string $kind = null): EventEnvelopeData
    {
        $payload = ['user_id' => $fixture['candidate'], 'club_id' => $fixture['club'], 'club_staff_id' => $fixture['staff'], 'verification_id' => $fixture['verification'], 'status' => $status];
        if ($kind !== null) {
            $payload['resolution_kind'] = $kind;
        }

        return new EventEnvelopeData(eventId: (string) Str::uuid7(), name: $kind !== null || in_array($status, ['approved', 'rejected', 'withdrawn'], true) ? 'clubs.staff_verification.resolved' : 'clubs.staff_verification.updated', schemaVersion: 1, occurredAt: now()->toDateTimeImmutable(), schoolId: $fixture['school'], actor: ['type' => 'system', 'id' => null], payload: $payload);
    }
}
