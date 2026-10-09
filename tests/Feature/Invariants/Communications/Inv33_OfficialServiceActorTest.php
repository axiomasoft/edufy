<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;
use Social\Application\Posts\PublishPost;
use Social\Contracts\SocialSurface;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Models\PostMeta;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 33', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => PostMeta::query()->where('kind', 'news')->count()))->toBe(0);
    });

    it('detector surface is the service-actor gate on official kinds', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $person = User::factory()->create(['birth_date' => now()->subYears(30)->toDateString()]);
        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(PublishPost::class)->handle(
            authorUserId: $person->id,
            surface: SocialSurface::SchoolPublic,
            schoolId: $school->id,
            kind: PostMetaKind::News,
            asServiceActor: true,
        )))->toThrow(InvalidArgumentException::class);
    });

    it('rejects official publication without a service actor grant', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $person = User::factory()->create(['birth_date' => now()->subYears(30)->toDateString()]);
        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(PublishPost::class)->handle(
            authorUserId: $person->id,
            surface: SocialSurface::SchoolPublic,
            schoolId: $school->id,
            kind: PostMetaKind::News,
            asServiceActor: true,
        )))->toThrow(InvalidArgumentException::class);
    });
});
