<?php

declare(strict_types=1);

use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Commerce\CreditGate;
use AiCore\Application\Ports\Commerce\CreditGateSubject;
use AiCore\Application\Ports\Commerce\GateDecision;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRunner;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Models\AiSession;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Gate\CreditGateService;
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

it('bills one tutor_realtime_media run with the session aggregate', function (): void {
    expect(app(CreditGate::class))->toBeInstanceOf(CreditGateService::class);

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
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CreditAccount::factory()->create([
        'holder_id' => $school->id,
        'balance' => '20.0000',
    ]));

    $sessionId = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): string => app(StartSession::class)->execute(
        studentId: $student->id,
        schoolId: $school->id,
        topicKey: $topic->topic_key,
        actorId: $actor->id,
    ));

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

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($actor, $sessionId, $spy): void {
        AiSession::query()->whereKey($sessionId)->update([
            'started_at' => now()->subMinutes(3),
        ]);

        $first = app(CloseSession::class)->execute(sessionId: $sessionId, actorId: $actor->id);
        $second = app(CloseSession::class)->execute(sessionId: $sessionId, actorId: $actor->id);
        $session = AiSession::query()->findOrFail($sessionId);
        $task = AiTask::query()->findOrFail($session->ai_task_id);

        expect($second)->toBe($first)
            ->and($task->agent_code)->toBe(AgentCode::TutorRealtimeMedia->value)
            ->and($task->subject_type)->toBe('ai_session')
            ->and($task->subject_id)->toBe($sessionId)
            ->and(AiTask::query()->where('subject_id', $sessionId)->count())->toBe(1)
            ->and($spy->calls)->toHaveCount(1)
            ->and($spy->calls[0]['agent'])->toBe(AgentCode::TutorRealtimeMedia->value)
            ->and($spy->calls[0]['estimate'])->toBe('3.0000')
            ->and(bccomp($spy->calls[0]['estimate'], '0', 4))->toBe(1);
    });
});
