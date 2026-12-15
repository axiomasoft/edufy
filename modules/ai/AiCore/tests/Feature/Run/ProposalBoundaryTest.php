<?php

declare(strict_types=1);

use AiCore\Application\Dictation\ConfirmDictation;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Dictation\DictationRouteUnavailable;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class);
beforeEach(fn () => seedAiTaskLifecycle());
afterEach(fn () => app(TenantContext::class)->clear());

it('confirms only an AI proposal and never writes Journal or Content truth', function (): void {
    $school = aiLifecycleSchool();
    $actor = UserRef::create();
    $student = UserRef::create();
    InteractiveWorld::world()->consent($actor->id, $student->id, $school->id, 'personal_data');
    $task = aiCreateTask($school->id, ['status' => AiTaskStatus::AwaitingConfirmation, 'initiated_by' => $actor->id, 'student_id' => $student->id]);
    aiInSchool($school->id, function () use ($task, $actor, $student, $school): void {
        DB::enableQueryLog();
        app(ConfirmAgentRun::class)->confirm($task->id, $actor->id);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        expect($queries)->not->toBeEmpty();
        foreach ($queries as $query) {
            expect($query['query'])->not->toMatch('/\b(jrn_|cnt_)[a-z_]+/i');
        }
        expect(AiTask::query()->findOrFail($task->id)->status)->toBe(AiTaskStatus::Completed)
            ->and(app(AgentTaskReader::class)->isAttested($task->id))->toBeTrue();
        InteractiveWorld::world()->consent($actor->id, $student->id, $school->id, 'personal_data', false);
        expect(app(AgentTaskReader::class)->isAttested($task->id))->toBeFalse();
    });
});

it('denies a different actor and revoked consent before changing the proposal', function (): void {
    $school = aiLifecycleSchool();
    $actor = UserRef::create();
    $student = UserRef::create();
    $world = InteractiveWorld::world();
    $world->consent($actor->id, $student->id, $school->id, 'personal_data');
    $task = aiCreateTask($school->id, ['status' => AiTaskStatus::AwaitingConfirmation, 'initiated_by' => $actor->id, 'student_id' => $student->id]);
    aiInSchool($school->id, function () use ($task, $actor, $student, $school, $world): void {
        expect(fn () => app(ConfirmAgentRun::class)->confirm($task->id, UserRef::create()->id))->toThrow(ValidationException::class);
        $world->consent($actor->id, $student->id, $school->id, 'personal_data', false);
        expect(fn () => app(ConfirmAgentRun::class)->confirm($task->id, $actor->id))->toThrow(ValidationException::class);
        expect(AiTask::query()->findOrFail($task->id)->status)->toBe(AiTaskStatus::AwaitingConfirmation);
    });
});

it('refuses product routes before any foreign command or AI transition', function (string $route): void {
    $school = aiLifecycleSchool();
    $actor = UserRef::create();
    $task = aiCreateTask($school->id, ['status' => AiTaskStatus::AwaitingConfirmation, 'initiated_by' => $actor->id]);
    aiInSchool($school->id, function () use ($task, $actor, $route): void {
        expect(fn () => app(ConfirmDictation::class)->confirm($task->id, $actor->id, routeTo: $route))->toThrow(DictationRouteUnavailable::class);
        expect(AiTask::query()->findOrFail($task->id)->status)->toBe(AiTaskStatus::AwaitingConfirmation);
    });
})->with(['jrn_behavior_notes', 'soc_posts']);

it('does not attest or confirm an unpaid proposal', function (): void {
    $school = aiLifecycleSchool();
    $actor = UserRef::create();
    $task = aiCreateTask($school->id, ['status' => AiTaskStatus::AwaitingConfirmation, 'initiated_by' => $actor->id, 'credits_cost' => '1.0000', 'reservation_id' => (string) str()->uuid7()]);
    aiInSchool($school->id, function () use ($task, $actor): void {
        expect(fn () => app(ConfirmAgentRun::class)->confirm($task->id, $actor->id))->toThrow(LogicException::class, 'AI output requires an admitted publication.');
        expect(AiTask::query()->findOrFail($task->id)->status)->toBe(AiTaskStatus::AwaitingConfirmation)
            ->and(app(AgentTaskReader::class)->isAttested($task->id))->toBeFalse();
    });
});
