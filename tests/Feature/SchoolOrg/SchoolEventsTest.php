<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;

it('persists an event and its participant in the event school context', function (): void {
    $type = SchoolType::factory()->create();
    $network = SchoolNetwork::factory()->create();
    $school = School::factory()->create(['type_id' => schoolEventModelKey($type), 'network_id' => schoolEventModelKey($network)]);
    $organizer = User::factory()->create();
    $participant = User::factory()->create();

    app(abstract: TenantContext::class)->runForSchool(schoolId: schoolEventModelKey($school), operation: function () use ($school, $organizer, $participant): void {
        $event = SchoolEvent::factory()->create(['school_id' => schoolEventModelKey($school), 'organizer_id' => schoolEventModelKey($organizer)]);
        $eventParticipant = SchoolEventParticipant::factory()->create(['event_id' => schoolEventModelKey($event), 'user_id' => schoolEventModelKey($participant)]);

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
