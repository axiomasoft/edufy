<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/voice-fixtures.php';
require_once __DIR__.'/../Lifecycle/support.php';

use AiCore\Application\Dictation\ConfirmDictation;
use AiCore\Application\Dictation\RouteDictationDraft;
use AiCore\Application\Dictation\StartDictation;
use AiCore\Contracts\AgentRunHandle;
use AiCore\Contracts\TopicRef;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Dictation\DictationRouteUnavailable;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\TchReport;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Voice\VoiceDriverNotConfigured;
use AiCore\Infrastructure\Voice\FakeVoiceSessionDriver;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Schema;

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
    config(['aicore.llm.driver' => 'fake', 'aicore.voice.driver' => 'fake']);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('rejects a voice session in production when the driver is empty', function (): void {
    config(['aicore.voice.driver' => null]);
    $previous = app()['env'];
    app()['env'] = 'production';

    try {
        $request = new VoiceSessionRequest(sessionId: 'session', studentId: 'student');
        expect(fn () => app(VoiceSessionPort::class)->open($request))
            ->toThrow(VoiceDriverNotConfigured::class, 'пустой драйвер');
    } finally {
        app()['env'] = $previous;
    }
});

it('routes a fake dictation into exactly one confirmed table', function (): void {
    config(['aicore.voice.driver' => 'fake']);
    $fixture = voiceInteractiveFixture();
    $sessionId = startVoiceInteractiveSession($fixture);
    $transcript = 'Ученик спокойно работал на уроке';

    $taskId = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId, $transcript): string {
        $handle = app(StartDictation::class)->execute(
            schoolId: $fixture['school']->id,
            sessionId: $sessionId,
            studentId: $fixture['student']->id,
            topicId: $fixture['topic']->id,
        );
        app(FakeVoiceSessionDriver::class)->emitFinalTranscript($handle, $transcript);

        return app(RouteDictationDraft::class)->execute(
            handle: $handle,
            transcript: $transcript,
            schoolId: $fixture['school']->id,
            teacherId: $fixture['actor']->id,
            studentId: $fixture['student']->id,
        );
    });

    aiExecuteQueuedRun($fixture['school']->id, new AgentRunHandle($taskId, AiTaskStatus::Queued->value));

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId, $taskId): void {
        $awaiting = AiTask::query()->findOrFail($taskId);
        expect($awaiting->status)->toBe(AiTaskStatus::AwaitingConfirmation)
            ->and($awaiting->external_session_id)->toStartWith('fake-')
            ->and(AiSession::query()->findOrFail($sessionId)->external_session_id)->toBe($awaiting->external_session_id);

        app(ConfirmDictation::class)->confirm(
            taskId: $taskId,
            actorId: $fixture['actor']->id,
        );

        $task = AiTask::query()->findOrFail($taskId);
        $report = TchReport::query()->where('ai_task_id', $taskId)->firstOrFail();

        expect($task->status)->toBe(AiTaskStatus::Completed)
            ->and($task->started_at)->not->toBeNull()
            ->and($task->confirmed_at)->not->toBeNull()
            ->and($task->confirmed_by)->toBe($fixture['actor']->id)
            ->and($task->finished_at)->not->toBeNull()
            ->and(AiTaskPayload::query()->where('ai_task_id', $taskId)->firstOrFail()->output['route_to'])->toBe('tch_reports')
            ->and(TchReport::query()->where('ai_task_id', $taskId)->count())->toBe(1)
            ->and($report->content_text)->toBe('Черновик отчёта')
            ->and($report->source)->toBe('dictated')
            ->and(Schema::hasTable('jrn_behavior_notes'))->toBeFalse();
    });
});

it('refuses a Journal route before changing the AI proposal', function (): void {
    config(['aicore.voice.driver' => 'fake']);
    $fixture = voiceInteractiveFixture();
    $sessionId = startVoiceInteractiveSession($fixture);
    $text = 'Похвала за аккуратную работу';

    $taskId = dictate($fixture, $sessionId, 'Хвалю ученика');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $taskId, $text): void {
        expect(fn () => app(ConfirmDictation::class)->confirm(
            taskId: $taskId,
            actorId: $fixture['actor']->id,
            routeTo: 'jrn_behavior_notes',
            text: $text,
            kind: 'praise',
            studentId: $fixture['student']->id,
        ))->toThrow(DictationRouteUnavailable::class, 'jrn_behavior_notes');
        expect(AiTask::query()->findOrFail($taskId)->status)->toBe(AiTaskStatus::AwaitingConfirmation)
            ->and(TchReport::query()->count())->toBe(0);
    });
});

it('creates no local report or payment intent when the initiator rejects a seeded free draft', function (): void {
    config(['aicore.voice.driver' => 'fake']);
    $fixture = voiceInteractiveFixture();
    $sessionId = startVoiceInteractiveSession($fixture);
    $taskId = dictate($fixture, $sessionId, 'Черновик, который не нужен');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $taskId): void {
        app(ConfirmDictation::class)->reject(
            taskId: $taskId,
            actorId: $fixture['actor']->id,
            reason: 'Не сохранять',
        );
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($taskId): void {
        expect(AiTask::query()->findOrFail($taskId)->status)->toBe(AiTaskStatus::Rejected)
            ->and(TchReport::query()->count())->toBe(0)
            ->and(Schema::hasTable('jrn_behavior_notes'))->toBeFalse();
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $taskId): void {
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $fixture['school']->id)->where('task_id', $taskId)->exists())->toBeFalse()
            ->and((float) AiTask::query()->findOrFail($taskId)->credits_cost)->toBe(0.0);
    });
});

it('refuses the Social product route before an AI transition', function (): void {
    config(['aicore.voice.driver' => 'fake']);
    $fixture = voiceInteractiveFixture();
    $sessionId = startVoiceInteractiveSession($fixture);
    $taskId = dictate($fixture, $sessionId, 'Пост для ленты');

    expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => app(ConfirmDictation::class)->confirm(
        taskId: $taskId,
        actorId: $fixture['actor']->id,
        routeTo: 'soc_posts',
        text: 'Текст поста',
    )))->toThrow(DictationRouteUnavailable::class, 'soc_posts');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($taskId): void {
        expect(AiTask::query()->findOrFail($taskId)->status)->toBe(AiTaskStatus::AwaitingConfirmation)
            ->and(TchReport::query()->count())->toBe(0);
    });
});

it('refuses a disabled owner capability before SQL or voice IO', function (): void {
    $fixture = voiceInteractiveFixture();
    $sessionId = startVoiceInteractiveSession($fixture);
    $voice = Mockery::mock(VoiceSessionPort::class);
    $voice->shouldNotReceive('open');
    app()->instance(VoiceSessionPort::class, $voice);
    $catalog = ServiceCatalog::read('capabilities.json');
    $catalog['capabilities']['ai.application.dictation.startdictation.execute']['available'] = false;
    $catalog['capabilities']['ai.application.dictation.startdictation.execute']['reason'] = 'test_disabled';
    $temporary = TestResourceGuard::storageRoot().'/disabled-dictation-catalog';
    mkdir($temporary.'/bootstrap/catalog', 0700, true);
    file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    $previous = base_path();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    try {
        app()->setBasePath($temporary);
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
            expect(fn () => app(StartDictation::class)->execute($fixture['school']->id, $sessionId, $fixture['student']->id))
                ->toThrow(CapabilityUnavailable::class, 'test_disabled');
        });
        expect($queries)->toBe([]);
    } finally {
        app()->setBasePath($previous);
    }
});

it('refuses another student session before opening the voice provider', function (): void {
    $fixture = voiceInteractiveFixture();
    $sessionId = startVoiceInteractiveSession($fixture);
    $other = UserRef::create();
    InteractiveWorld::world()->enroll($fixture['school']->id, $other->id);
    InteractiveWorld::world()->consent($fixture['actor']->id, $other->id, null, 'voice_processing');
    $voice = Mockery::mock(VoiceSessionPort::class);
    $voice->shouldNotReceive('open');
    app()->instance(VoiceSessionPort::class, $voice);
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId, $other): void {
        expect(fn () => app(StartDictation::class)->execute($fixture['school']->id, $sessionId, $other->id))->toThrow(ModelNotFoundException::class);
        expect(AiSession::query()->findOrFail($sessionId)->external_session_id)->toBeNull();
    });
});

/** @param array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef} $fixture */
function dictate(array $fixture, string $sessionId, string $transcript): string
{
    $taskId = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId, $transcript): string {
        $handle = app(StartDictation::class)->execute(
            schoolId: $fixture['school']->id,
            sessionId: $sessionId,
            studentId: $fixture['student']->id,
            topicId: $fixture['topic']->id,
        );
        app(FakeVoiceSessionDriver::class)->emitFinalTranscript($handle, $transcript);

        return app(RouteDictationDraft::class)->execute(
            handle: $handle,
            transcript: $transcript,
            schoolId: $fixture['school']->id,
            teacherId: $fixture['actor']->id,
            studentId: $fixture['student']->id,
        );
    });
    aiExecuteQueuedRun($fixture['school']->id, new AgentRunHandle($taskId, AiTaskStatus::Queued->value));

    return $taskId;
}
