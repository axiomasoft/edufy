<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;
use Social\Application\Posts\PublishPost;
use Social\Application\SocialGateException;
use Social\Contracts\SocialSurface;
use Social\Domain\Models\PostMeta;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 32', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => PostMeta::query()->whereNotNull('about_student_id')->count()))->toBe(0);
    });

    it('detector returns rows where about_student_id is outside the school', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $other = School::factory()->create();
        $author = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()])->id;
        socialRunForSchool(schoolId: $other->id, operation: fn () => SchoolEnrollment::factory()->create(['school_id' => $other->id, 'student_id' => $student, 'status' => 'active']));
        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(PublishPost::class)->handle(
            authorUserId: $author->id,
            surface: SocialSurface::ClassCommunity,
            schoolId: $school->id,
            aboutStudentId: $student,
        )))->toThrow(SocialGateException::class);
    });

    it('rejects about_student_id from another school', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $other = School::factory()->create();
        $author = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()])->id;
        socialRunForSchool(schoolId: $other->id, operation: fn () => SchoolEnrollment::factory()->create(['school_id' => $other->id, 'student_id' => $student, 'status' => 'active']));
        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(PublishPost::class)->handle(
            authorUserId: $author->id,
            surface: SocialSurface::ClassCommunity,
            schoolId: $school->id,
            aboutStudentId: $student,
        )))->toThrow(SocialGateException::class);
    });
});
