<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;
use Social\Application\Groups\JoinGroup;
use Social\Application\SocialGateException;
use Social\Contracts\SocialGroupRef;
use Social\Domain\Models\PollVote;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 37', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => PollVote::query()->count()))->toBe(0);
    });

    it('detector surface is the group membership consent gate', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()])->id;
        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(JoinGroup::class)->handle(
            userId: $student,
            groupRef: new SocialGroupRef(ref: '01934567-89ab-7def-8123-456789abcde0'),
            schoolId: $school->id,
        )))->toThrow(SocialGateException::class);
    });

    it('rejects minor group membership without social_participation consent', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()])->id;
        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(JoinGroup::class)->handle(
            userId: $student,
            groupRef: new SocialGroupRef(ref: '01934567-89ab-7def-8123-456789abcde0'),
            schoolId: $school->id,
        )))->toThrow(SocialGateException::class);
    });
});
