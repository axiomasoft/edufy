<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;

/**
 * Producer payload of contingent.enrollment.activated. The event contract has no recipient_ids.
 *
 * @return array<string, mixed>
 */
function enrollmentNotificationContourPayload(): array
{
    return [
        'enrollment_id' => '01920000-0000-7000-8000-000000000521',
        'student_id' => '01920000-0000-7000-8000-000000000522',
        'education_form' => 'full_time',
        'entry_basis' => 'initial',
        'class_enrollment_id' => '01920000-0000-7000-8000-000000000523',
    ];
}

function enrollmentNotificationContourEvent(): EventEnvelopeData
{
    return new EventEnvelopeData(
        eventId: '01920000-0000-7000-8000-000000000524',
        name: 'contingent.enrollment.activated',
        schemaVersion: 1,
        occurredAt: new DateTimeImmutable('2026-10-22T10:00:00+00:00'),
        schoolId: '01920000-0000-7000-8000-000000000525',
        actor: ['type' => 'user', 'id' => '01920000-0000-7000-8000-000000000526'],
        payload: enrollmentNotificationContourPayload(),
    );
}

it('keeps the enrollment route on the existing event and does not invent recipients', function (): void {
    $routes = require dirname(__DIR__, 3).'/resources/event-routing.php';

    expect($routes['contingent.enrollment.activated'])->toBe(['category' => 'enrollment', 'audience' => 'student'])
        ->and(enrollmentNotificationContourPayload())->not->toHaveKey('recipient_ids');
});

it('refuses the enrollment event before any notification while route admission is closed', function (): void {
    $listener = app(RouteDomainEventListener::class);
    $event = enrollmentNotificationContourEvent();

    expect(fn () => $listener->handle($event))->toThrow(CapabilityUnavailable::class, 'notifications.events.route');
    expect(fn () => $listener->handle($event))->toThrow(CapabilityUnavailable::class, 'notifications.events.route');
    $schoolId = $event->schoolId ?? throw new LogicException('Enrollment event school is required.');
    $count = app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), fn (): int => Notification::query()->count());
    expect($count)->toBe(0);
});
