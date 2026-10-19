<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;
use Notifications\Application\Routing\ResolveRecipients;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\ParentLinks;

// C1.1: split from modules/school/Contingent/tests/Feature/Foundation/ContingentFoundationTest.php. Recipient resolution
// of a school event is the notifications owner's routing (ResolveRecipients); the school only emits the event. The
// cross-service check belongs to the school audience intent of C1.2 (pending:C1.2).
it('ContingentFoundation routes staff verification to the declared user without adding their parents', function (): void {
    $staff = User::factory()->create();
    $parent = User::factory()->create();
    ParentLinks::link(parentId: $parent->id, studentId: $staff->id);
    $school = School::factory()->create()->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($staff): void {
        $event = new EventEnvelopeData(eventId: (string) Str::uuid(), name: 'contingent.staff_verification.resolved', schemaVersion: 1, occurredAt: new DateTimeImmutable, schoolId: app(TenantContext::class)->key()->storedId(), actor: ['type' => 'system', 'id' => null], payload: ['user_id' => $staff->id]);
        /** @var array<string,array{category:string,audience:string,entity_field?:string,visibility?:string}> $routes */
        $routes = require dirname(base_path(), 2).'/modules/notifications/Notifications/resources/event-routing.php';
        $recipients = app(ResolveRecipients::class)->resolve(event: $event, route: $routes[$event->name]);
        expect($recipients)->toBe([$staff->id]);
    });
});
