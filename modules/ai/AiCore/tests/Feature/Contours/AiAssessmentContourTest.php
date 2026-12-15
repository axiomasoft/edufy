<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Clients\Commerce\HttpCommerceReservations;
use AiCore\Tests\Support\CommerceEntitlements;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\ErasureRequests;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\UserRef;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(ServiceTestCase::class, CommittedRunDatabase::class);

require_once __DIR__.'/../Lifecycle/support.php';

beforeEach(function (): void {
    $this->previousLlmDriver = getenv('AICORE_LLM_DRIVER');
    putenv('AICORE_LLM_DRIVER=fake');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $catalog = new ContractCatalog(aiAssessmentContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'commerce', 'ai',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/ai-assessment-'.bin2hex(random_bytes(4)), $autoload))->start();
    app()->instance(CommerceReservations::class, new HttpCommerceReservations(new WireClient(
        $catalog, $this->double->endpoint(), ['connect' => 0.4, 'default' => 0.4, 'sensitive' => 0.4],
    )));
    seedAiTaskLifecycle();
    config(['aicore.llm.driver' => 'fake']);
    InteractiveWorld::bind();
    ErasureRequests::bind();
    AiAgent::query()->where('code', AgentCode::HomeworkCheck->value)->update(['credit_price' => '1.5000']);
    app()->forgetInstance(StartAgentRun::class);
    app()->forgetInstance(AgentRunner::class);
});

afterEach(function (): void {
    $this->double?->stop();
    app(TenantContext::class)->clear();
    $previous = $this->previousLlmDriver;
    putenv($previous === false ? 'AICORE_LLM_DRIVER' : 'AICORE_LLM_DRIVER='.$previous);
});

it('publishes one unattested homework proposal after a reserved fake run and confirms it once', function (): void {
    $reservation = '01920000-0000-7000-8000-0000000000b1';
    aiAssessmentPlan($reservation);
    [$school, $actor, $request] = aiAssessmentRequest();
    $handle = aiInSchool($school->id, fn () => app(AgentRunner::class)->run($request));
    $again = aiInSchool($school->id, fn () => app(AgentRunner::class)->run($request));

    aiInSchool($school->id, function () use ($school, $actor, $handle, $again, $reservation): void {
        expect($again->taskId)->toBe($handle->taskId)->and($again->reused)->toBeTrue()
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->count())->toBe(1);
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->where('task_id', $handle->taskId)->sole();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        $reader = app(AgentTaskReader::class);
        $output = $reader->output($handle->taskId);
        expect(AiTask::query()->whereKey($handle->taskId)->sole()->status)->toBe(AiTaskStatus::AwaitingConfirmation)
            ->and($reader->isAttested($handle->taskId))->toBeFalse()
            ->and($output['preview']['ai_suggested_value'] ?? null)->toBe('5')
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->reservation_id)->toBe($reservation)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('captured');
        expect(fn () => app(ConfirmAgentRun::class)->confirm($handle->taskId, UserRef::create()->id))->toThrow(ValidationException::class);
        app(ConfirmAgentRun::class)->confirm($handle->taskId, $actor->id);
        expect($reader->isAttested($handle->taskId))->toBeTrue()
            ->and($reader->output($handle->taskId))->toBe($output)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('captured')
            ->and(AiTask::query()->whereKey($handle->taskId)->sole()->status)->toBe(AiTaskStatus::Completed);
    });
});

it('does not reserve or create a task without consent or a commerce grant', function (string $gap): void {
    $reservation = '01920000-0000-7000-8000-0000000000b2';
    aiAssessmentPlan($reservation, 'reject');
    [$school, $actor, $request] = aiAssessmentRequest(consent: $gap !== 'consent');
    if ($gap === 'entitlement') {
        app(CommerceEntitlements::class)->disable($school->id, AgentCode::HomeworkCheck->value);
    }

    aiInSchool($school->id, function () use ($school, $request): void {
        expect(fn () => app(AgentRunner::class)->run($request))->toThrow(ValidationException::class);
        expect(AiTask::query()->where('ai_tasks.school_id', $school->id)->count())->toBe(0)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->count())->toBe(0);
    });
})->with(['consent', 'entitlement']);

it('keeps an uncertain reserve and hides the proposal when commerce does not answer', function (string $scenario): void {
    $reservation = '01920000-0000-7000-8000-0000000000b3';
    aiAssessmentPlan($reservation, 'success', $scenario);
    [$school, $actor, $request] = aiAssessmentRequest();

    aiInSchool($school->id, function () use ($school, $request): void {
        expect(fn () => app(AgentRunner::class)->run($request))->toThrow(ValidationException::class);
        expect(AiTask::query()->where('ai_tasks.school_id', $school->id)->count())->toBe(0)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe(AiRunIntent::UNKNOWN)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->reservation_id)->toBeNull();
    });
})->with(['timeout', 'unavailable']);

it('refuses a second body for the same operation without a second task', function (): void {
    $reservation = '01920000-0000-7000-8000-0000000000b4';
    aiAssessmentPlan($reservation);
    [$school, $actor, $request] = aiAssessmentRequest();
    $changed = new AgentRunRequest(
        agentCode: $request->agentCode, schoolId: $request->schoolId,
        input: ['assignment_description' => 'Другое задание', 'content_text' => 'Другой ответ', 'answers' => null],
        subjectType: $request->subjectType, subjectId: $request->subjectId, studentId: $request->studentId,
        initiatedBy: $request->initiatedBy, operationId: $request->operationId,
    );

    aiInSchool($school->id, function () use ($school, $request, $changed): void {
        app(AgentRunner::class)->run($request);
        expect(fn () => app(AgentRunner::class)->run($changed))->toThrow(ValidationException::class);
        expect(AiTask::query()->where('ai_tasks.school_id', $school->id)->count())->toBe(1)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->count())->toBe(1);
    });
});

it('does not publish a proposal when the capture reply is lost', function (): void {
    $reservation = '01920000-0000-7000-8000-0000000000b5';
    aiAssessmentPlan($reservation, 'timeout');
    [$school, $actor, $request] = aiAssessmentRequest();
    $handle = aiInSchool($school->id, fn () => app(AgentRunner::class)->run($request));

    aiInSchool($school->id, function () use ($school, $handle): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->where('task_id', $handle->taskId)->sole();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($intent->state)->toBe('authorized')
            ->and($intent->settlement_action)->toBe('capture')
            ->and($intent->settlement_operation_id)->toBe($execution->id)
            ->and($intent->settlement_outcome)->toBe('unknown')
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull()
            ->and(app(AgentTaskReader::class)->isAttested($handle->taskId))->toBeFalse();
    });
});

function aiAssessmentContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/commerce') && is_dir($dir.'/contracts/ai')) {
            return $dir.'/contracts';
        }
    }

    throw new RuntimeException('contracts/ not found above the test');
}

function aiAssessmentPlan(string $reservation, string $capture = 'success', string $reserve = 'success'): void
{
    $lease = now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z');
    $reserved = ['scenario' => 'success', 'data' => ['result' => ['reservation_id' => $reservation, 'lease_expires_at' => $lease]]];
    test()->double->plan([
        'commerce.reservations.reserve' => $reserve === 'success' ? $reserved : ['scenario' => $reserve],
        'commerce.reservations.capture' => $capture === 'success'
            ? ['scenario' => 'success', 'data' => ['result' => ['reservation_id' => $reservation, 'state' => 'captured']]]
            : ['scenario' => $capture],
        'commerce.reservations.status' => ['scenario' => 'success', 'data' => ['result' => [
            'reservation_id' => $reservation, 'state' => 'captured', 'lease_expires_at' => $lease,
        ]]],
    ]);
}

/** @return array{0: object, 1: UserRef, 2: AgentRunRequest} */
function aiAssessmentRequest(bool $consent = true): array
{
    $school = aiLifecycleSchool();
    $actor = UserRef::create();
    $student = UserRef::create();
    if ($consent) {
        InteractiveWorld::world()->consent($actor->id, $student->id, $school->id, 'personal_data');
    }

    return [$school, $actor, new AgentRunRequest(
        agentCode: AgentCode::HomeworkCheck->value,
        schoolId: $school->id,
        input: ['assignment_description' => 'Решить задачи 1–3.', 'content_text' => 'Ответ ученика', 'answers' => null],
        subjectType: 'jrn_submissions',
        subjectId: (string) Str::uuid7(),
        studentId: $student->id,
        initiatedBy: $actor->id,
        operationId: (string) Str::uuid7(),
    )];
}
