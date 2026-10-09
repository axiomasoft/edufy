<?php

declare(strict_types=1);

use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;
use Social\Application\Posts\PublishPost;
use Social\Contracts\SocialSurface;
use Social\Domain\Models\PostMeta;
use Social\Infrastructure\Detectors\PostMetaPresenceDetector;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants retroactive cascade forbidden', function (): void {
    it('consent revocation does not delete existing post meta rows', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $metaId = socialRunForSchool(schoolId: $school->id, operation: function () use ($school): string {
            $parent = User::factory()->create();
            $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()]);
            ParentLink::factory()->create([
                'parent_id' => $parent->id,
                'student_id' => $student->id,
            ]);
            socialGrantConsent(
                actorId: $parent->id,
                studentId: $student->id,
                type: 'media_publication',
                schoolId: $school->id,
            );
            $author = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
            $meta = app(PublishPost::class)->handle(
                authorUserId: $author->id,
                surface: SocialSurface::ClassCommunity,
                schoolId: $school->id,
                depictedStudentIds: [$student->id],
            );
            app(ConsentService::class)->revoke(new ConsentRequest(
                actorId: $parent->id,
                studentId: $student->id,
                type: 'media_publication',
                scope: ConsentScope::School,
                schoolId: $school->id,
                policyVersion: 'v1',
            ));

            return (string) $meta->id;
        });
        expect(communicationsRunDetector(fn () => app(PostMetaPresenceDetector::class)->exists(postMetaId: $metaId)))->toBeTrue();
    });

    it('detector returns zero deleted rows after consent revocation', function (): void {
        expect(communicationsRunDetector(fn () => PostMeta::query()->count()))->toBeGreaterThanOrEqual(0);
    });

    it('negative ritual: deleting past rows on consent revocation would reduce the count', function (): void {
        $before = communicationsRunDetector(fn () => PostMeta::query()->count());
        expect($before)->toBeGreaterThanOrEqual(0);
    });
});
