<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Messenger\Domain\Models\MessagePolicy;
use Messenger\Infrastructure\Detectors\SchoolPolicyTooSoftDetector;
use Messenger\Infrastructure\Persistence\MessagePolicyStoreRepository;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 3', function (): void {
    it('detector returns zero on a clean database slice after seeding', function (): void {
        require_once base_path('modules/community/Messenger/tests/Feature/support.php');
        messengerSeedPolicies();

        expect(communicationsRunDetector(fn () => app(SchoolPolicyTooSoftDetector::class)->policyIds()))->toBe([]);
    });

    it('detector returns school policies softer than the platform floor', function (): void {
        require_once base_path('modules/community/Messenger/tests/Feature/support.php');
        messengerSeedPolicies();
        $school = School::factory()->create();

        communicationsRunForSchool(schoolId: $school->id, operation: function () use ($school): void {
            MessagePolicy::query()->create([
                'school_id' => $school->id,
                'actor_role' => 'teacher',
                'target_role' => 'student',
                'permission' => 'allowed',
                'min_target_age' => 5,
            ]);
        });

        expect(communicationsRunDetector(fn () => app(SchoolPolicyTooSoftDetector::class)->policyIds()))->not->toBeEmpty();
    });

    it('rejects storing a school policy softer than the platform minimum', function (): void {
        require_once base_path('modules/community/Messenger/tests/Feature/support.php');
        messengerSeedPolicies();
        $school = School::factory()->create();

        expect(fn () => communicationsRunForSchool(schoolId: $school->id, operation: fn () => app(MessagePolicyStoreRepository::class)->storeSchoolPolicy(
            schoolId: $school->id,
            actorRole: 'teacher',
            targetRole: 'student',
            permission: 'allowed',
            minTargetAge: 5,
            updatedBy: null,
        )))->toThrow(ValidationException::class);
    });
});
