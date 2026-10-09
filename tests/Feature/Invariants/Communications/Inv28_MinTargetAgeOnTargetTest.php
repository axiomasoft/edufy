<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Messenger\Domain\Models\MessagePolicy;
use Messenger\Infrastructure\Detectors\SchoolMinTargetAgeTooLowDetector;
use Messenger\Infrastructure\Persistence\MessagePolicyStoreRepository;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 28', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        require_once base_path('modules/community/Messenger/tests/Feature/support.php');
        messengerSeedPolicies();
        expect(communicationsRunDetector(fn () => app(SchoolMinTargetAgeTooLowDetector::class)->policyIds()))->toBe([]);
    });

    it('detector returns school rows with min_target_age below platform floor', function (): void {
        require_once base_path('modules/community/Messenger/tests/Feature/support.php');
        messengerSeedPolicies();
        $school = School::factory()->create();
        $platformAge = messengerRunPlatform(fn () => MessagePolicy::query()
            ->whereNull('school_id')
            ->where('actor_role', 'teacher')
            ->where('target_role', 'student')
            ->value('min_target_age'));
        communicationsRunForSchool(schoolId: $school->id, operation: fn () => MessagePolicy::query()->create([
            'school_id' => $school->id,
            'actor_role' => 'teacher',
            'target_role' => 'student',
            'permission' => 'forbidden',
            'min_target_age' => max(0, (int) $platformAge - 1),
        ]));
        expect(communicationsRunDetector(fn () => app(SchoolMinTargetAgeTooLowDetector::class)->policyIds()))->not->toBeEmpty();
    });

    it('rejects saving school min_target_age below the platform floor', function (): void {
        require_once base_path('modules/community/Messenger/tests/Feature/support.php');
        messengerSeedPolicies();
        $school = School::factory()->create();
        expect(fn () => communicationsRunForSchool(schoolId: $school->id, operation: fn () => app(MessagePolicyStoreRepository::class)->storeSchoolPolicy(
            schoolId: $school->id,
            actorRole: 'teacher',
            targetRole: 'student',
            permission: 'forbidden',
            minTargetAge: 5,
            updatedBy: null,
        )))->toThrow(ValidationException::class);
    });
});
