<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Clubs\Application\Ports\Notifications\NotificationChannel;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Infrastructure\Listeners\SchoolEnrollmentClosedListener;
use Contingent\Contracts\TransferProcess;
use Database\Seeders\DatabaseSeeder;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Domain\Models\DomainEventInbox;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\InboxDeduplicator;
use Tests\Support\EnrollmentOrderFixture;
use Tests\Support\Scenarios\TransferWorld;
use Tests\TestCase;

require_once dirname(__DIR__, 2).'/Support/functions.php';

beforeEach(function (): void {
    clubsOwnerWorld($this);
    /** @var TestCase $this */
    $this->seed(DatabaseSeeder::class);
});

afterEach(function (): void {
    clubsOwnerRestore();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('SC-TRANSFER-014 closes only the donor school club through the registered consumer', function (): void {
    $world = TransferWorld::withSchools('A', 'B', 'C');
    $tenant = app(TenantContext::class);
    foreach ([$world->student, $world->school('A')->actor, $world->school('B')->actor, $world->school('C')->actor] as $user) {
        foreach (NotificationChannel::cases() as $channel) {
            NotificationPreference::factory()->create([
                'user_id' => $user->id,
                'category' => 'enrollment',
                'channel' => $channel,
                'is_enabled' => $channel === NotificationChannel::InApp,
            ]);
        }
    }

    $schoolMember = $world->school('A')->run(function () use ($world): ClubMember {
        $club = Club::factory()->create(['school_id' => $world->schoolIds['A']]);

        return ClubMember::factory()->create([
            'club_id' => $club->id,
            'student_id' => $world->student->id,
            'school_id' => $world->schoolIds['A'],
            'created_by' => $world->actorIds['A'],
            'status' => 'active',
        ]);
    });
    $otherSchoolMember = $world->school('C')->run(function () use ($world): ClubMember {
        $club = Club::factory()->create(['school_id' => $world->schoolIds['C']]);

        return ClubMember::factory()->create([
            'club_id' => $club->id,
            'student_id' => $world->student->id,
            'school_id' => $world->schoolIds['C'],
            'created_by' => $world->actorIds['C'],
            'status' => 'active',
        ]);
    });
    $externalMember = $tenant->runFor(TenantKey::platform(), function () use ($world): ClubMember {
        $club = Club::factory()->create(['school_id' => null]);

        return ClubMember::factory()->create([
            'club_id' => $club->id,
            'student_id' => $world->student->id,
            'school_id' => null,
            'created_by' => $world->student->id,
            'status' => 'active',
        ]);
    });

    p52CompleteClubTransfer($world);

    $registry = app(EventRegistry::class);
    expect($registry->definition('contingent.enrollment.activated', 1)['subscribers'])
        ->not->toContain('clubs.close_school_memberships')
        ->and($registry->definition('contingent.school_enrollment.closed', 1)['subscribers'])
        ->toContain('clubs.close_school_memberships');

    $world->school('A')->run(function () use ($registry, $schoolMember, $world): void {
        $outbox = DomainEventOutbox::query()
            ->where('name', 'contingent.school_enrollment.closed')
            ->sole();
        $event = new EventEnvelopeData(
            eventId: $outbox->id,
            name: $outbox->name,
            schemaVersion: $outbox->schema_version,
            occurredAt: $outbox->occurred_at,
            schoolId: $outbox->school_id,
            actor: ['type' => $outbox->actor_type ?? throw new LogicException('Expected event actor type.'), 'id' => $outbox->actor_id],
            payload: $outbox->payload,
        );
        $subscriber = $registry->subscriber('clubs.close_school_memberships');

        expect($event->schoolId)->toBe($world->schoolIds['A'])
            ->and($event->payload)->toMatchArray([
                'student_id' => $world->student->id,
                'enrollment_id' => $world->schoolEnrollmentIds['A'],
                'left_at' => '2026-09-15',
                'exit_basis' => 'transfer',
            ])
            ->and($subscriber)->toBeArray()
            ->and(is_array($subscriber) ? $subscriber[0] : null)->toBeInstanceOf(SchoolEnrollmentClosedListener::class);

        $inbox = app(InboxDeduplicator::class);
        expect($inbox->process($event, 'clubs.close_school_memberships', $subscriber))->toBeTrue()
            ->and($inbox->process($event, 'clubs.close_school_memberships', $subscriber))->toBeFalse();

        $closed = ClubMember::query()->findOrFail($schoolMember->id);
        expect($closed->status->value)->toBe('left')
            ->and($closed->reason)->toBe('закрыто процессом contingent.school_enrollment.closed')
            ->and(DomainEventInbox::query()
                ->where('event_id', $event->eventId)
                ->where('consumer_key', 'clubs.close_school_memberships')
                ->count())->toBe(1);
    });

    expect($world->school('C')->run(fn () => ClubMember::query()->findOrFail($otherSchoolMember->id)->status->value))->toBe('active')
        ->and($tenant->runFor(TenantKey::platform(), fn () => ClubMember::query()->findOrFail($externalMember->id)->status->value))->toBe('active');
});

function p52CompleteClubTransfer(TransferWorld $world): void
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

// Membership consumer: moved from ClubMembershipProcessTest; runs with the school->academy enrollment-closed event delivery.
it('closes only school memberships when a school enrollment is closed', function (): void {
    $tenant = app(TenantContext::class);
    $school = clubsSchool();
    $otherSchool = clubsSchool();
    $student = clubsAccount();
    $schoolClub = $tenant->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $otherSchoolClub = $tenant->runFor(new TenantKey('school', $otherSchool->id), fn (): Club => Club::factory()->create(['school_id' => $otherSchool->id]));
    $externalClub = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create());
    $schoolMember = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::factory()->create(['club_id' => $schoolClub->id, 'student_id' => $student->id, 'school_id' => $school->id, 'created_by' => $student->id, 'status' => 'active']));
    $otherSchoolMember = $tenant->runFor(new TenantKey('school', $otherSchool->id), fn (): ClubMember => ClubMember::factory()->create(['club_id' => $otherSchoolClub->id, 'student_id' => $student->id, 'school_id' => $otherSchool->id, 'created_by' => $student->id, 'status' => 'active']));
    $externalMember = $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create(['club_id' => $externalClub->id, 'student_id' => $student->id, 'school_id' => null, 'created_by' => $student->id, 'status' => 'active']));
    $event = new EventEnvelopeData(eventId: (string) Str::uuid7(), name: 'contingent.school_enrollment.closed', schemaVersion: 1, occurredAt: new DateTimeImmutable, schoolId: $school->id, actor: ['type' => 'system', 'id' => null], payload: ['student_id' => $student->id]);

    $tenant->runFor(new TenantKey('school', $school->id), fn () => app(SchoolEnrollmentClosedListener::class)->handle($event));
    $tenant->runFor(new TenantKey('school', $school->id), fn () => app(SchoolEnrollmentClosedListener::class)->handle($event));

    $closed = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::query()->findOrFail($schoolMember->id));
    expect($closed->status->value)->toBe('left');
    expect($closed->reason)->toBe('закрыто процессом contingent.school_enrollment.closed');
    expect($tenant->runFor(new TenantKey('school', $otherSchool->id), fn () => ClubMember::query()->findOrFail($otherSchoolMember->id)->status->value))->toBe('active');
    expect($tenant->runFor(TenantKey::platform(), fn () => ClubMember::query()->findOrFail($externalMember->id)->status->value))->toBe('active');
});
