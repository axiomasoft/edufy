<?php

declare(strict_types=1);

use Clubs\Domain\Events\ClubMembershipChanged;

it('declares the membership notification event as a stable enrollment route', function (): void {
    $registry = json_decode(file_get_contents(base_path('modules/academy/Clubs/resources/events-registry.json')), true, flags: JSON_THROW_ON_ERROR);
    $event = collect($registry['events'])->firstWhere('name', 'clubs.membership.changed');

    expect($event)->toMatchArray([
        'schema_version' => 1,
        'owner_module' => 'Clubs',
        'class' => ClubMembershipChanged::class,
        'emitters' => ['Clubs'],
        'subscribers' => ['notify.route_event'],
        'cancellable' => false,
        'status' => 'active',
    ]);
    $routes = require base_path('modules/notifications/Notifications/resources/event-routing.php');
    expect($routes['clubs.membership.changed'])->toBe(['category' => 'enrollment', 'audience' => 'student']);
});
