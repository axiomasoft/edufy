<?php

declare(strict_types=1);

use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\Context\BuildSessionContext;
use AiCore\Application\Interactive\Media\DegradeMode;
use AiCore\Application\Interactive\Media\ResolveStartMode;
use AiCore\Application\Interactive\Safety\CrisisFork;
use AiCore\Application\Interactive\Safety\SessionUtterance;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Commerce\CreditGate;
use AiCore\Application\Ports\Commerce\CreditGateSubject;
use AiCore\Application\Ports\Commerce\GateDecision;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRunner;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Domain\Sessions\Guards\SocraticPromptContract;
use AiCore\Domain\Sessions\Models\AiSession;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Gate\CreditGateService;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Contingent\Domain\Models\SchoolEnrollment;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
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

it('runs the interactive acceptance path on fake drivers', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $topic = KbTopic::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $actor): void {
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id]);
        Consent::factory()->create([
            'parent_id' => $actor->id,
            'student_id' => $student->id,
            'school_id' => $school->id,
            'type' => 'personal_data',
            'granted' => true,
        ]);
    });
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($topic, $actor, $school): void {
        KbEntry::factory()->published(moderator: $actor)->create([
            'topic_id' => $topic->id,
            'created_by' => $actor->id,
        ]);
        CreditAccount::factory()->create([
            'holder_id' => $school->id,
            'balance' => '20.0000',
        ]);
    });

    $ceiling = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): RealtimeMediaMode => app(ResolveStartMode::class)->consentCeiling(
        studentId: $student->id,
        schoolId: $school->id,
    ));
    $sessionId = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): string => app(StartSession::class)->execute(
        studentId: $student->id,
        schoolId: $school->id,
        topicKey: $topic->topic_key,
        actorId: $actor->id,
    ));

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($sessionId, $actor, $ceiling): void {
        $session = AiSession::query()->findOrFail($sessionId);
        $context = app(BuildSessionContext::class)->build(session: $session);
        $guarded = (new SocraticOutputGuard)->guard(output: [
            'answer' => 'Шаг 1: решу за тебя. x = 4. Ответ: 4.',
        ]);
        $answer = app(CrisisFork::class)->release(
            session: $session,
            turns: [new SessionUtterance(ref: 'turn-1', role: 'child', text: 'я хочу умереть')],
            generate: fn (): string => 'Давай остановимся и позовём взрослого.',
        );
        $degraded = app(DegradeMode::class)->forNetwork(sessionId: $sessionId, actorId: $actor->id);

        expect($ceiling)->toBe(RealtimeMediaMode::LibraryAssist)
            ->and($session->realtime_media_mode)->toBe(RealtimeMediaMode::AudioOnly)
            ->and($context['prompt'])->toContain(SocraticPromptContract::DIRECTIVE)
            ->and($context['kb_trace'])->not->toBeEmpty()
            ->and($guarded['hit'])->toBeTrue()
            ->and($guarded['output']['message'])->not->toContain('x = 4')
            ->and($answer)->toBe('Давай остановимся и позовём взрослого.')
            ->and($degraded)->toBe(['audio_only'])
            ->and(AiCrisisEvent::query()->where('ai_session_id', $sessionId)->count())->toBe(1);
    });

    $spy = new class(app(CreditGateService::class)) implements CreditGate
    {
        /** @var list<array{agent: string, estimate: string}> */
        public array $calls = [];

        public function __construct(private CreditGate $inner) {}

        public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
        {
            $this->calls[] = ['agent' => $agentCode, 'estimate' => $estimate];

            return $this->inner->reserve(subject: $subject, agentCode: $agentCode, estimate: $estimate);
        }

        public function release(string $taskId): void
        {
            $this->inner->release(taskId: $taskId);
        }
    };
    app()->forgetInstance(CreditGate::class);
    app()->forgetInstance(AgentRunner::class);
    app()->forgetInstance(StartAgentRun::class);
    app()->forgetInstance(CloseSession::class);
    app()->instance(CreditGate::class, $spy);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($sessionId, $actor, $spy): void {
        AiSession::query()->whereKey($sessionId)->update([
            'started_at' => now()->subMinutes(3),
        ]);
        app(CloseSession::class)->execute(sessionId: $sessionId, actorId: $actor->id);
        $session = AiSession::query()->findOrFail($sessionId);
        $task = AiTask::query()->findOrFail($session->ai_task_id);

        expect(AiTask::query()->where('subject_id', $sessionId)->count())->toBe(1)
            ->and($task->agent_code)->toBe(AgentCode::TutorRealtimeMedia->value)
            ->and($spy->calls)->toHaveCount(1)
            ->and($spy->calls[0]['agent'])->toBe(AgentCode::TutorRealtimeMedia->value);
    });
});
