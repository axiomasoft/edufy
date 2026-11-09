<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Social\Application\Posts\PublishPost;
use Social\Contracts\SocialSurface;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Models\PostMeta;
use Social\Infrastructure\Drivers\FakeSocialDriver;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

it('allows only admin director and methodist service actors to publish school news', function (string $position): void {
    socialUseFakeDriver();
    $school = School::factory()->create();
    $actor = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
    socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $actor, $position): void {
        SchoolStaff::factory()->create([
            'school_id' => $school->id,
            'user_id' => $actor->id,
            'position' => $position,
            'is_active' => true,
        ]);
        $post = app(PublishPost::class)->handle(
            authorUserId: $actor->id,
            surface: SocialSurface::SchoolPublic,
            schoolId: $school->id,
            kind: PostMetaKind::News,
            body: 'school notice',
            asServiceActor: true,
        );

        expect(app(FakeSocialDriver::class)->posts[$post->sockit_post_ref]['author_id'])->toBe($actor->id)
            ->and($post->kind)->toBe(PostMetaKind::News)
            ->and(app(FakeSocialDriver::class)->publishCallCount)->toBe(1);
    });
})->with(['admin', 'director', 'methodist']);

it('denies a student and linked parent from publishing official school news before the provider call', function (): void {
    socialUseFakeDriver();
    $school = School::factory()->create();
    $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()]);
    $parent = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
    socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $student, $parent): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        StudentEnrollment::factory()->create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'is_active' => true,
        ]);
        ParentLink::factory()->create([
            'parent_id' => $parent->id,
            'student_id' => $student->id,
            'relation' => 'parent',
            'consent_given' => true,
        ]);

        foreach ([$student, $parent] as $actor) {
            expect(fn () => app(PublishPost::class)->handle(
                authorUserId: $actor->id,
                surface: SocialSurface::SchoolPublic,
                schoolId: $school->id,
                kind: PostMetaKind::News,
                body: 'unauthorized notice',
                asServiceActor: true,
            ))->toThrow(InvalidArgumentException::class);
        }

        expect(app(FakeSocialDriver::class)->publishCallCount)->toBe(0)
            ->and(PostMeta::query()->count())->toBe(0)
            ->and(app(FakeSocialDriver::class)->posts)->toBe([]);
    });
});

it('rejects an AI agent UUID as a publication actor while permitting an explicit human post linked to its task', function (): void {
    socialUseFakeDriver();
    $this->seed(AiAgentsSeeder::class);
    $school = School::factory()->create();
    $agent = AiAgent::query()->where('code', 'homework_check')->firstOrFail();
    $human = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()]);
    socialRunForSchool(schoolId: $school->id, operation: function () use ($agent, $school, $human): void {
        $task = AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => 'homework_check',
            'school_id' => $school->id,
        ]);

        expect(fn () => app(PublishPost::class)->handle(
            authorUserId: (string) $agent->id,
            surface: SocialSurface::SchoolPublic,
            schoolId: $school->id,
            body: 'agent-originated draft',
            aiTaskId: (string) $task->id,
        ))->toThrow(InvalidArgumentException::class, 'Actor user does not exist.');
        expect(app(FakeSocialDriver::class)->publishCallCount)->toBe(0)
            ->and(PostMeta::query()->count())->toBe(0);

        $post = app(PublishPost::class)->handle(
            authorUserId: $human->id,
            surface: SocialSurface::SchoolPublic,
            schoolId: $school->id,
            body: 'human-reviewed AI draft',
            aiTaskId: (string) $task->id,
        );

        expect(app(FakeSocialDriver::class)->posts[$post->sockit_post_ref]['author_id'])->toBe($human->id)
            ->and($post->ai_task_id)->toBe((string) $task->id)
            ->and(app(FakeSocialDriver::class)->publishCallCount)->toBe(1)
            ->and(count(app(FakeSocialDriver::class)->posts))->toBe(1);
    });
});
