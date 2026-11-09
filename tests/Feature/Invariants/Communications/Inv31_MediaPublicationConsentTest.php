<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

describe('CommunicationsInvariants inv 31', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => PostMeta::query()->whereNotNull('depicted_student_ids')->count()))->toBe(0);
    });

    it('detector returns post meta with depicted students lacking consent', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $author = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()])->id;
        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(PublishPost::class)->handle(
            authorUserId: $author->id,
            surface: SocialSurface::ClassCommunity,
            schoolId: $school->id,
            depictedStudentIds: [$student],
        )))->toThrow(SocialGateException::class);
    });

    it('rejects depicted students without media_publication consent', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $author = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()])->id;
        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(PublishPost::class)->handle(
            authorUserId: $author->id,
            surface: SocialSurface::ClassCommunity,
            schoolId: $school->id,
            depictedStudentIds: [$student],
        )))->toThrow(SocialGateException::class);
    });
});
