<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Model;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;
use SchoolOrg\Tests\Support\CanonicalAccount as User;

it('persists an event and its participant in the event school context', function (): void {
    $type = SchoolType::factory()->create();
    $network = SchoolNetwork::factory()->create();
    $school = School::factory()->create(['type_id' => schoolEventModelKey($type), 'network_id' => schoolEventModelKey($network)]);
    $organizer = User::factory()->create();
    $participant = User::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', schoolEventModelKey($school)), function () use ($school, $organizer, $participant): void {
        $event = SchoolEvent::factory()->create(['school_id' => schoolEventModelKey($school), 'organizer_id' => $organizer->id]);
        $eventParticipant = SchoolEventParticipant::factory()->create(['event_id' => schoolEventModelKey($event), 'user_id' => $participant->id]);

        expect($eventParticipant->event_id)->toBe(schoolEventModelKey($event));
    });
});

function schoolEventModelKey(Model $model): string
{
    $key = $model->getKey();

    if (! is_string($key)) {
        throw new LogicException('The SchoolEvent fixture must persist UUID keys.');
    }

    return $key;
}
