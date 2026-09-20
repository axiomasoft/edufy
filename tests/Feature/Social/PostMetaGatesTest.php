<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;
use Social\Application\Groups\JoinGroup;
use Social\Application\Posts\PromotePost;
use Social\Application\Posts\PublishPost;
use Social\Application\Privacy\ScopeProjector;
use Social\Application\SocialGateException;
use Social\Contracts\PostPublicationStatus;
use Social\Contracts\SocialGroupRef;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialSurface;
use Social\Domain\Enums\AgeBand;
use Social\Infrastructure\Drivers\FakeSocialDriver;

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

    it('creates promoted copies in pending state only', function (): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $director = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);

        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $director): void {
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $director->id, 'position' => 'director']);

            $meta = app(PromotePost::class)->handle(
                authorUserId: $director->id,
                sourcePostRef: '01934567-89ab-7def-8123-456789abcdef',
                schoolId: $school->id,
                body: 'public copy',
            );

            $stored = app(FakeSocialDriver::class)->posts[$meta->sockit_post_ref];

            expect($stored['status'])->toBe(PostPublicationStatus::Pending->value);
        });
    });

    it('rejects minor group membership without social_participation consent', function (): void {
        socialUseFakeDriver();
        $school = School::factory()->create();
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()])->id;

        expect(fn () => socialRunForSchool(schoolId: $school->id, operation: fn () => app(JoinGroup::class)->handle(
            userId: $student,
            groupRef: new SocialGroupRef(ref: '01934567-89ab-7def-8123-456789abcde0'),
            schoolId: $school->id,
        )))->toThrow(SocialGateException::class);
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
