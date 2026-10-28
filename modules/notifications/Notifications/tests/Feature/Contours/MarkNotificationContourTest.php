<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Routing\ResolveRecipients;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;

/**
 * Producer payload of journal.mark.published. The event contract has no recipient_ids.
 *
 * @return array<string, mixed>
 */
function markNotificationContourPayload(): array
{
    return [
        'mark_id' => '01920000-0000-7000-8000-000000000531',
        'student_id' => '01920000-0000-7000-8000-000000000532',
    ];
}

function markNotificationContourEvent(): EventEnvelopeData
{
    return new EventEnvelopeData(
        eventId: '01920000-0000-7000-8000-000000000534',
        name: 'journal.mark.published',
        schemaVersion: 1,
        occurredAt: new DateTimeImmutable('2026-10-22T10:00:00+00:00'),
        schoolId: '01920000-0000-7000-8000-000000000535',
        actor: ['type' => 'user', 'id' => '01920000-0000-7000-8000-000000000536'],
        payload: markNotificationContourPayload(),
    );
}

it('keeps the mark route on the existing event and does not invent recipients', function (): void {
    $routes = require dirname(__DIR__, 3).'/resources/event-routing.php';
    $event = markNotificationContourEvent();
    $recipients = new ResolveRecipients;

    expect($routes['journal.mark.published'])->toBe([
        'category' => 'grades',
        'audience' => 'student',
        'entity_field' => 'mark_id',
        'visibility' => 'mark',
    ])->and(markNotificationContourPayload())->not->toHaveKey('recipient_ids')
        ->and($recipients->resolve(event: $event, route: $routes['journal.mark.published']))->toBe([])
        ->and($recipients->potentialParentIds($event, ['audience' => 'student']))->toBe([]);
});

it('refuses the mark event before any notification while route admission is closed', function (): void {
    $listener = app(RouteDomainEventListener::class);
    $event = markNotificationContourEvent();

    expect(fn () => $listener->handle($event))->toThrow(CapabilityUnavailable::class, 'notifications.events.route');
    expect(fn () => $listener->handle($event))->toThrow(CapabilityUnavailable::class, 'notifications.events.route');
    $schoolId = $event->schoolId ?? throw new LogicException('Mark event school is required.');
    $count = app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), fn (): int => Notification::query()->count());
    expect($count)->toBe(0);
});
