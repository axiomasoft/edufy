<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Illuminate\Support\Facades\File;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Application\Routing\ResolveRecipients;
use Notifications\Contracts\NotificationCategory;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;

it('NotificationRouting routes every currently emitted P2–P4 event through data', function (): void {
    $routes = require dirname(__DIR__, 3).'/resources/event-routing.php';
    $registry = new EventRoutingRegistry(routes: $routes);

    foreach ([
        'contingent.enrollment.activated', 'journal.lesson.amended', 'journal.lesson.cancelled',
        'journal.mark.published', 'journal.mark.corrected', 'journal.dispute.resolved',
        'journal.behavior.recorded', 'journal.absence.marked', 'journal.homework.issued',
        'journal.homework.returned',
        'moderation.complaint.reported', 'moderation.sanction.issued', 'moderation.appeal.resolved',
    ] as $event) {
        expect(NotificationCategory::tryFrom($registry->routeFor(eventName: $event)['category']))->not->toBeNull();
    }
});

it('NotificationRouting does not directly read journal tables', function (): void {
    $source = implode('', array_map(static fn ($file): string => $file->getContents(), File::allFiles(dirname(__DIR__, 3).'/src')));

    expect($source)->not->toContain('jrn_');
});

it('NotificationRouting resolves its public-contract listener from the container', function (): void {
    expect(app(RouteDomainEventListener::class))->toBeInstanceOf(RouteDomainEventListener::class);
});

it('returns recipient ids supplied by the owner and does not expand parents', function (): void {
    $student = '01920000-0000-7000-8000-0000000000c1';
    $parent = '01920000-0000-7000-8000-0000000000c2';
    $recipients = new ResolveRecipients;
    $event = new EventEnvelopeData(
        eventId: '00000000-0000-4000-8000-000000000001',
        name: 'contingent.enrollment.activated',
        schemaVersion: 1,
        occurredAt: new DateTimeImmutable,
        schoolId: null,
        actor: ['type' => 'system', 'id' => null],
        payload: ['student_id' => $student, 'recipient_ids' => [$student, $parent]],
    );

    expect($recipients->resolve(event: $event, route: ['category' => 'enrollment', 'audience' => 'student']))
        ->toBe([$student, $parent])
        ->and($recipients->potentialParentIds($event, ['audience' => 'student']))->toBe([]);
});
