<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Contingent\Contracts\TransferProcess;
use Database\Seeders\DatabaseSeeder;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Messenger\Application\Gate\GateConnectionContext;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Application\Ports\Notifications\NotificationCategory;
use Messenger\Application\Ports\Notifications\NotificationChannel;
use Messenger\Contracts\GateDenyCode;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Domain\Models\DomainEventInbox;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\InboxDeduplicator;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use Social\Application\Resolvers\ContourResolver;
use Tests\Support\EnrollmentOrderFixture;
use Tests\Support\Scenarios\TransferWorld;
use Tests\TestCase;

uses(RefreshDatabase::class);

require_once __DIR__.'/support.php';

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->seed(DatabaseSeeder::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('SC-COMMS-001 closes donor access, keeps history, and routes transfer notice only to the student and parent', function (): void {
    messengerSeedPolicies();
    $world = TransferWorld::withSchools('A', 'B', 'C');
    $world->student->forceFill(['birth_date' => '2013-09-15'])->save();
    $parent = User::factory()->create();
    $unrelated = User::factory()->create();
    ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $world->student->id]);

    foreach ([$world->student, $parent, $unrelated, ...array_map(fn (string $key): User => $world->school($key)->actor, ['A', 'B', 'C'])] as $user) {
        foreach (NotificationChannel::cases() as $channel) {
            NotificationPreference::factory()->create([
                'user_id' => $user->id,
                'category' => NotificationCategory::Enrollment,
                'channel' => $channel,
                'is_enabled' => $channel === NotificationChannel::InApp,
            ]);
        }
    }

    foreach (['A', 'C'] as $key) {
        $world->school($key)->run(function () use ($key, $world): void {
            ClassSubject::factory()->create([
                'school_id' => $world->schoolIds[$key],
                'class_id' => $world->school($key)->class->id,
                'group_id' => null,
                'teacher_id' => $world->actorIds[$key],
                'discipline_id' => Discipline::factory(),
            ]);
        });
    }

    $authorize = function (string $key) use ($world) {
        app()->forgetInstance(MessengerGate::class);

        return $world->school($key)->run(fn () => app(MessengerGate::class)->authorizeConnection(new GateConnectionContext(
            actorUserId: $world->actorIds[$key],
            actorRole: 'teacher',
            targetUserId: $world->student->id,
            targetRole: 'student',
            schoolId: $world->schoolIds[$key],
            classId: $world->school($key)->class->id,
        )));
    };

    expect($authorize('A')->allowed)->toBeTrue()
        ->and($authorize('C')->allowed)->toBeTrue()
        ->and($world->school('A')->run(fn (): array => app(ContourResolver::class)->classAudience($world->school('A')->class->id, false)))
        ->toContain($world->student->id);

    p53CompleteCommunicationsTransfer($world);

    $donorDecision = $authorize('A');
    expect($donorDecision->allowed)->toBeFalse()
        ->and($donorDecision->denyCode)->toBe(GateDenyCode::AdultStrangerChild)
        ->and($authorize('C')->allowed)->toBeTrue();

    $world->school('A')->run(function () use ($world): void {
        expect(app(ContourResolver::class)->classAudience($world->school('A')->class->id, false))
            ->not->toContain($world->student->id)
            ->and(app(ContourResolver::class)->classAudience($world->school('A')->class->id))
            ->toContain($world->student->id);
    });
    $world->school('C')->run(fn () => expect(app(ContourResolver::class)->classAudience($world->school('C')->class->id, false))->toContain($world->student->id));

    $world->school('B')->run(function () use ($parent, $unrelated, $world): void {
        $outbox = DomainEventOutbox::query()->where('name', 'contingent.transfer.completed')->sole();
        $event = new EventEnvelopeData(
            eventId: $outbox->id,
            name: $outbox->name,
            schemaVersion: $outbox->schema_version,
            occurredAt: $outbox->occurred_at,
            schoolId: $outbox->school_id,
            actor: ['type' => $outbox->actor_type ?? throw new LogicException('Expected event actor type.'), 'id' => $outbox->actor_id],
            payload: $outbox->payload,
        );
        $subscriber = app(EventRegistry::class)->subscriber('notify.route_event');
        $inbox = app(InboxDeduplicator::class);

        expect($inbox->process($event, 'notify.route_event', $subscriber))->toBeTrue()
            ->and($inbox->process($event, 'notify.route_event', $subscriber))->toBeFalse();

        $recipients = Notification::query()
            ->get()
            ->filter(fn (Notification $notification): bool => ($notification->data['event_id'] ?? null) === $event->eventId)
            ->pluck('notifiable_id')
            ->sort()
            ->values()
            ->all();
        $expected = [$world->student->id, $parent->id];
        sort($expected);

        expect($recipients)->toBe($expected)
            ->and($recipients)->not->toContain($unrelated->id)
            ->and(DomainEventInbox::query()->where('event_id', $event->eventId)->where('consumer_key', 'notify.route_event')->count())->toBe(1);
    });
});

function p53CompleteCommunicationsTransfer(TransferWorld $world): void
{
    $transferId = $world->school('A')->run(function () use ($world): string {
        $process = app(TransferProcess::class);
        $id = $process->initiate([
            'student_id' => $world->student->id,
            'from_school_id' => $world->schoolIds['A'],
            'to_school_id' => $world->schoolIds['B'],
        ], $world->actorIds['A']);
        $process->fire('transfer.submit', $id, [], $world->actorIds['A']);
        $process->fire('transfer.donor_release', $id, EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release', subjectId: $id), $world->actorIds['A']);

        return $id;
    });

    $world->school('B')->run(function () use ($transferId, $world): void {
        $process = app(TransferProcess::class);
        $process->fire('transfer.accept', $transferId, EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $transferId), $world->actorIds['B']);
        $process->fire('transfer.complete', $transferId, [], $world->actorIds['B']);
    });
}
