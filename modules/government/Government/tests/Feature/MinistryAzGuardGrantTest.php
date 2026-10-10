<?php

declare(strict_types=1);

use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Domain\Models\MinistryStaff;
use Government\Infrastructure\Authorization\LocalMinistryAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('grants ministry permissions from government staff and not from a platform flag', function (): void {
    $staff = MinistryStaff::factory()->create();
    $auth = app(MinistryAuthorization::class);
    expect($auth)->toBeInstanceOf(LocalMinistryAuthorization::class);
    $allowed = $auth->withinContext(
        userId: $staff->user_id,
        panelId: 'gov',
        type: 'ministry',
        id: $staff->ministry_id,
        operation: fn (): bool => $auth->grants(userId: $staff->user_id, panelId: 'gov', permission: 'gov.schools.dashboard.view'),
    );
    expect($allowed)->toBeTrue()
        ->and($auth->lastException)->toBeNull()
        ->and($auth->isPlatformAdmin($staff->user_id))->toBeFalse()
        ->and($auth->grants(userId: $staff->user_id, panelId: 'gov', permission: 'gov.schools.dashboard.view'))->toBeFalse();
});
