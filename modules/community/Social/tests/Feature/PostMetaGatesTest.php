<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;
use Social\Application\Groups\JoinGroup;
use Social\Application\Posts\PromotePost;
use Social\Application\Posts\PublishPost;
use Social\Application\Privacy\ScopeProjector;
use Social\Application\SocialGateException;
use Social\Contracts\SocialGroupRef;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialSurface;
use Social\Domain\Enums\AgeBand;
use Social\Domain\Enums\PostMetaKind;
use Social\Infrastructure\Detectors\PromotedWithoutPendingDetector;
use Social\Infrastructure\Drivers\FakeSocialDriver;
use Social\Infrastructure\Erasure\SocialErasureHandler;

uses(RefreshDatabase::class);
require_once __DIR__.'/support.php';

describe('Social post meta gates', function (): void {
    it('rejects unknown-age actors on public surfaces', function (): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $author = User::factory()->create(['birth_date' => null]);

        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(PublishPost::class)->handle(
            authorUserId: $author->id,
            surface: SocialSurface::SchoolPublic,
            schoolId: $school->id,
            body: 'news',
        )))->toThrow(SocialGateException::class);
        expect(app(FakeSocialDriver::class)->publishCallCount)->toBe(0);
    });

    it('rejects depicted students without media_publication consent', function (): void {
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

    it('rejects about_student_id from another school', function (): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $otherSchool = School::factory()->create();
        $author = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()])->id;

        socialRunForSchool(schoolId: $otherSchool->id, operation: fn () => SchoolEnrollment::factory()->create([
            'school_id' => $otherSchool->id,
            'student_id' => $student,
            'status' => 'active',
        ]));

        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(PublishPost::class)->handle(
            authorUserId: $author->id,
            surface: SocialSurface::ClassCommunity,
            schoolId: $school->id,
            aboutStudentId: $student,
        )))->toThrow(SocialGateException::class);
    });

    it('stages promotion until human confirmation and publishes exactly once', function (): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $director = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
        $outsider = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $director, $outsider): void {
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $director->id, 'position' => 'director']);
            $original = app(PublishPost::class)->handle(authorUserId: $director->id, surface: SocialSurface::ClassCommunity,
                schoolId: $school->id, body: 'private original');
            $driver = app(FakeSocialDriver::class);
            $originalPost = $driver->posts[$original->sockit_post_ref];
            $promotion = app(PromotePost::class)->handle(authorUserId: $director->id,
                sourcePostRef: $original->sockit_post_ref, schoolId: $school->id, body: 'public copy');
            expect($promotion->sockit_post_ref)->toBeNull()
                ->and($promotion->confirmed_at)->toBeNull()
                ->and($driver->publishCallCount)->toBe(1);
            expect(fn () => app(PromotePost::class)->confirm(promotionId: $promotion->id, confirmedBy: $outsider->id))
                ->toThrow(InvalidArgumentException::class);
            expect($driver->publishCallCount)->toBe(1);
            $meta = app(PromotePost::class)->confirm(promotionId: $promotion->id, confirmedBy: $director->id);
            $again = app(PromotePost::class)->confirm(promotionId: $promotion->id, confirmedBy: $director->id);
            expect($again->id)->toBe($meta->id)
                ->and($meta->source_post_ref)->toBe($original->sockit_post_ref)
                ->and($driver->publishCallCount)->toBe(2)
                ->and($driver->posts[$original->sockit_post_ref])->toBe($originalPost)
                ->and($driver->publicPostRefs(postRefs: [$meta->sockit_post_ref]))->toBe([$meta->sockit_post_ref])
                ->and($promotion->fresh()->confirmed_by)->toBe($director->id)
                ->and($promotion->fresh()->confirmed_at)->not->toBeNull()
                ->and(app(PromotedWithoutPendingDetector::class)->postMetaIds())->toBe([]);
        });
    });

    it('rechecks child consent before confirming a staged promotion', function (): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $director = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()]);
        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $director, $student): void {
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $director->id, 'position' => 'director']);
            SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'status' => 'active']);
            Consent::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'parent_id' => $director->id,
                'type' => 'media_publication', 'granted_at' => now()->subDay()]);
            $promotion = app(PromotePost::class)->handle(authorUserId: $director->id,
                sourcePostRef: '01934567-89ab-7def-8123-456789abcdef', schoolId: $school->id, aboutStudentId: $student->id);
            Consent::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'parent_id' => $director->id,
                'type' => 'media_publication', 'granted' => false]);
            expect(fn () => app(PromotePost::class)->confirm(promotionId: $promotion->id, confirmedBy: $director->id))
                ->toThrow(SocialGateException::class);
            expect(app(FakeSocialDriver::class)->publishCallCount)->toBe(0)
                ->and($promotion->fresh()->sockit_post_ref)->toBeNull();
        });
    });

    it('checks every public child consent before calling the publication driver', function (bool $about, bool $depicted, bool $revoked): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $author = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()]);
        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $author, $student, $about, $depicted, $revoked): void {
            SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'status' => 'active']);
            if ($revoked) {
                Consent::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'parent_id' => $author->id, 'type' => 'media_publication', 'granted_at' => now()->subDay()]);
                Consent::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'parent_id' => $author->id, 'type' => 'media_publication', 'granted' => false]);
            }
            expect(fn () => app(PublishPost::class)->handle(
                authorUserId: $author->id, surface: SocialSurface::SchoolPublic,
                schoolId: $school->id, kind: PostMetaKind::Achievement,
                aboutStudentId: $about ? $student->id : null,
                depictedStudentIds: $depicted ? [$student->id] : null,
            ))->toThrow(SocialGateException::class);
            expect(app(FakeSocialDriver::class)->publishCallCount)->toBe(0)
                ->and(app(FakeSocialDriver::class)->posts)->toBe([]);
        });
    })->with(['about only' => [true, false, false], 'depicted only' => [false, true, false], 'revoked about and depicted' => [true, true, true]]);

    it('erases promotion staging content and prevents its later publication', function (): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $director = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
        $promotion = socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $director) {
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $director->id, 'position' => 'director']);

            return app(PromotePost::class)->handle(authorUserId: $director->id,
                sourcePostRef: '01934567-89ab-7def-8123-456789abcdef', schoolId: $school->id, body: 'personal draft');
        });
        app(SocialErasureHandler::class)->erase(subjectUserId: $director->id);
        socialRunForSchool(schoolId: $school->id, operation: function () use ($promotion, $director): void {
            expect($promotion->fresh()->body)->toBeNull()
                ->and($promotion->fresh()->author_user_id)->toBeNull();
            expect(fn () => app(PromotePost::class)->confirm(promotionId: $promotion->id, confirmedBy: $director->id))
                ->toThrow(SocialGateException::class);
            expect(app(FakeSocialDriver::class)->publishCallCount)->toBe(0);
        });
    });

    it('publishes public metadata only with current consent for every mentioned child', function (): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $author = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
        $about = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()]);
        $depicted = User::factory()->create(['birth_date' => now()->subYears(13)->toDateString()]);
        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $author, $about, $depicted): void {
            SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $about->id, 'status' => 'active']);
            foreach ([$about, $depicted] as $student) {
                Consent::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'parent_id' => $author->id, 'type' => 'media_publication']);
            }
            $post = app(PublishPost::class)->handle(
                authorUserId: $author->id, surface: SocialSurface::SchoolPublic,
                schoolId: $school->id, kind: PostMetaKind::Achievement,
                aboutStudentId: $about->id, depictedStudentIds: [$depicted->id],
            );
            expect($post->about_student_id)->toBe($about->id)
                ->and($post->depicted_student_ids)->toBe([$depicted->id])
                ->and(app(FakeSocialDriver::class)->publishCallCount)->toBe(1)
                ->and(app(FakeSocialDriver::class)->posts[$post->sockit_post_ref]['privacy']['scope'])->toBe('public');
        });
    });

    it('rejects minor group membership without social_participation consent', function (?int $age): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $student = User::factory()->create(['birth_date' => $age === null ? null : now()->subYears($age)->toDateString()])->id;

        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(JoinGroup::class)->handle(
            userId: $student,
            groupRef: new SocialGroupRef(ref: '01934567-89ab-7def-8123-456789abcde0'),
            schoolId: $school->id,
        )))->toThrow(SocialGateException::class);
        expect(app(FakeSocialDriver::class)->groupMembers)->toBe([]);
    })->with(['minor' => [12], 'unknown age' => [null]]);

    it('allows minor group membership with current social_participation consent', function (): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()]);
        $parent = User::factory()->create();
        $group = new SocialGroupRef(ref: '01934567-89ab-7def-8123-456789abcde0');
        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $student, $parent, $group): void {
            Consent::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'parent_id' => $parent->id, 'type' => 'social_participation']);
            app(JoinGroup::class)->handle(userId: $student->id, groupRef: $group, schoolId: $school->id);
            expect(app(FakeSocialDriver::class)->groupMembers[$group->ref])->toBe([$student->id]);
        });
    });

    it('rejects production calls when the social driver is not configured', function (): void {
        config(['social.driver' => null]);

        expect(fn () => app(SocialPort::class)->publish(
            authorUserId: (string) User::factory()->create()->id,
            surface: SocialSurface::ClassCommunity,
            privacy: app(ScopeProjector::class)->project(
                surface: SocialSurface::ClassCommunity,
                ageBand: AgeBand::Adult,
            ),
        ))->toThrow(LogicException::class, 'Social contour driver is not configured');
    });
});
