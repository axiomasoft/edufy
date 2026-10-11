<?php

declare(strict_types=1);

use AiCore\Application\Interactive\AbortSession;
use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Jobs\SweepIdleSessionsJob;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Contingent\Domain\Models\SchoolEnrollment;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
    $this->seed(AiAgentsSeeder::class);
    app(EnsureTaskPartitions::class)->execute();
    config(['aicore.llm.driver' => 'fake']);
});

afterEach(fn () => app(TenantContext::class)->clear());

/** @return array{school: School, student: User, actor: User, topic: KbTopic} */
function interactiveFixture(bool $withConsent = true): array
{
    $school = School::factory()->create();
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $topic = KbTopic::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $actor, $withConsent): void {
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id]);
        if ($withConsent) {
            Consent::factory()->create([
                'parent_id' => $actor->id,
                'student_id' => $student->id,
                'school_id' => $school->id,
                'type' => 'personal_data',
                'granted' => true,
            ]);
        }
    });

    return compact('school', 'student', 'actor', 'topic');
}

/** @param array{school: School, student: User, actor: User, topic: KbTopic} $fixture */
function startInteractiveSession(array $fixture): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): string => app(StartSession::class)->execute(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
        topicKey: $fixture['topic']->topic_key,
        actorId: $fixture['actor']->id,
    ));
}

describe('AiSessionLifecycle', function (): void {
    it('allows exactly active to ended, aborted, or expired and rejects four terminal edges', function (): void {
        $fixture = interactiveFixture();

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
            $ended = startInteractiveSession($fixture);
            app(CloseSession::class)->execute(sessionId: $ended, actorId: $fixture['actor']->id);

            $aborted = startInteractiveSession($fixture);
            app(AbortSession::class)->execute(sessionId: $aborted, actorId: $fixture['actor']->id);

            $expired = startInteractiveSession($fixture);
            app(StateMachinePort::class)->fire(
                edge: 'session.expire',
                subjectType: 'ai_session',
                subjectId: $expired,
                payload: ['actor_id' => null, 'reason' => 'test'],
            );

            expect(AiSession::query()->findOrFail($ended)->status)->toBe(AiSessionStatus::Ended)
                ->and(AiSession::query()->findOrFail($aborted)->status)->toBe(AiSessionStatus::Aborted)
                ->and(AiSession::query()->findOrFail($expired)->status)->toBe(AiSessionStatus::Expired);

            foreach ([
                [$ended, 'session.abort'],
                [$ended, 'session.expire'],
                [$aborted, 'session.end'],
                [$expired, 'session.end'],
            ] as [$sessionId, $edge]) {
                expect(fn () => app(StateMachinePort::class)->fire(
                    edge: $edge,
                    subjectType: 'ai_session',
                    subjectId: $sessionId,
                ))->toThrow(LogicException::class, 'Ребро недоступно');
            }
        });
    });

    it('rejects a direct SQL status update outside StateMachinePort', function (): void {
        $fixture = interactiveFixture();
        $sessionId = startInteractiveSession($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => expect(
            fn () => DB::table('ai_sessions')->where('id', $sessionId)->update(['status' => 'ended']),
        )->toThrow(LogicException::class, 'Прямой UPDATE status'));
    });

    it('denies missing consent and a draft course module before creating a session', function (): void {
        $withoutConsent = interactiveFixture(withConsent: false);
        app(TenantContext::class)->runFor(new TenantKey('school', $withoutConsent['school']->id), function () use ($withoutConsent): void {
            expect(fn () => app(StartSession::class)->execute(
                studentId: $withoutConsent['student']->id,
                schoolId: $withoutConsent['school']->id,
                topicKey: $withoutConsent['topic']->topic_key,
            ))->toThrow(ValidationException::class);
            expect(AiSession::query()->count())->toBe(0);
        });

        $fixture = interactiveFixture();
        $draft = CntModule::factory()->create(['status' => ContentModuleStatus::Decomposed->value]);
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $draft): void {
            expect(fn () => app(StartSession::class)->execute(
                studentId: $fixture['student']->id,
                schoolId: $fixture['school']->id,
                contentModuleId: $draft->id,
            ))->toThrow(ValidationException::class, 'опубликованного модуля');
        });
    });

    it('uses the real AgentRunner output and double close creates exactly one run', function (): void {
        $fixture = interactiveFixture();
        $sessionId = startInteractiveSession($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
            $first = app(CloseSession::class)->execute(sessionId: $sessionId, actorId: $fixture['actor']->id);
            $second = app(CloseSession::class)->execute(sessionId: $sessionId, actorId: $fixture['actor']->id);
            $session = AiSession::query()->findOrFail($sessionId);
            $task = AiTask::query()->findOrFail($session->ai_task_id);

            expect($first['preview'] ?? null)->toBe('stub')
                ->and($second)->toBe($first)
                ->and($task->status)->toBe(AiTaskStatus::Completed)
                ->and($task->model)->toBe('fake-llm')
                ->and(AiTask::query()->where('subject_type', 'ai_session')->where('subject_id', $sessionId)->count())->toBe(1)
                ->and(DomainEventOutbox::query()->where('name', 'aicore.session.closed')->count())->toBe(1);
        });
    });

    it('expires idle sessions with an aggregate and is idempotent', function (): void {
        $fixture = interactiveFixture();
        $sessionId = startInteractiveSession($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($sessionId): void {
            $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
            $session->timestamps = false;
            $session->forceFill([
                'tasks_total' => 3,
                'tasks_completed' => 2,
                'updated_at' => now()->subHours(2),
            ])->save();
        });

        expect(app(SweepIdleSessionsJob::class)->sweep($fixture['school']->id))->toBe(1)
            ->and(app(SweepIdleSessionsJob::class)->sweep($fixture['school']->id))->toBe(0);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($sessionId): void {
            $session = AiSession::query()->findOrFail($sessionId);
            $task = AiTask::query()->findOrFail($session->ai_task_id);
            $payload = DB::table('ai_task_payloads')->where('ai_task_id', $task->id)->value('input');
            $decoded = is_string($payload) ? json_decode($payload, true, flags: JSON_THROW_ON_ERROR) : $payload;

            expect($session->status)->toBe(AiSessionStatus::Expired)
                ->and($decoded['aggregate'] ?? null)->toMatchArray(['tasks_total' => 3, 'tasks_completed' => 2])
                ->and(AiTask::query()->where('subject_id', $sessionId)->count())->toBe(1);
        });
    });

    it('registers both interactive commands on the production console path', function (): void {
        expect(array_keys(Artisan::all()))->toContain('ai:sessions:sweep', 'ai:eval:tutor');
    });
});
