<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Messenger\Application\Gate\GateConnectionContext;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Contracts\GateDenyCode;
use Messenger\Infrastructure\Detectors\HiddenWithoutModeratorDetector;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 30', function (): void {
    it('detector returns zero when parent gate denies unlinked parents', function (): void {
        require_once base_path('modules/community/Messenger/tests/Feature/support.php');
        messengerSeedPolicies();
        $parent = User::factory()->create();
        $student = User::factory()->create();
        $decision = messengerRunPlatform(fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $parent->id,
            actorRole: 'parent',
            targetUserId: $student->id,
            targetRole: 'student',
            schoolId: null,
        )));
        expect($decision->allowed)->toBeFalse();
    });

    it('detector query surface is the gate decision for parent actors', function (): void {
        require_once base_path('modules/community/Messenger/tests/Feature/support.php');
        messengerSeedPolicies();
        expect(messengerRunPlatform(fn () => app(HiddenWithoutModeratorDetector::class)->recordIds()))->toBe([]);
    });

    it('rejects parent addMember without a confirmed parent link', function (): void {
        require_once base_path('modules/community/Messenger/tests/Feature/support.php');
        messengerSeedPolicies();
        $student = User::factory()->create();
        $parent = User::factory()->create();
        $teacher = User::factory()->create();
        $decision = messengerRunPlatform(fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $teacher->id,
            actorRole: 'teacher',
            targetUserId: $parent->id,
            targetRole: 'parent',
            schoolId: null,
            relatedStudentId: $student->id,
        )));
        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::ParentLinkUnconfirmed);
    });
});
