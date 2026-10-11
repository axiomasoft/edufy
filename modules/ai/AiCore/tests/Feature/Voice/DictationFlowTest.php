<?php

declare(strict_types=1);

require_once dirname(__DIR__, 6).'/tests/Support/ai-voice-fixtures.php';

use AiCore\Application\Dictation\ConfirmDictation;
use AiCore\Application\Dictation\RouteDictationDraft;
use AiCore\Application\Dictation\StartDictation;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Dictation\DictationRouteUnavailable;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\TchReport;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Voice\VoiceDriverNotConfigured;
use AiCore\Infrastructure\Voice\FakeVoiceSessionDriver;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Journal\Domain\Models\BehaviorNote;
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
            ->and(BehaviorNote::query()->count())->toBe(0);
    });
});

it('writes the table the teacher chose on confirm', function (): void {
    config(['aicore.voice.driver' => 'fake']);
    $fixture = voiceInteractiveFixture();
    $sessionId = startVoiceInteractiveSession($fixture);
    $text = 'Похвала за аккуратную работу';

    $taskId = dictate($fixture, $sessionId, 'Хвалю ученика');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $taskId, $text): void {
        app(ConfirmDictation::class)->confirm(
            taskId: $taskId,
            actorId: $fixture['actor']->id,
            routeTo: 'jrn_behavior_notes',
            text: $text,
            kind: 'praise',
            studentId: $fixture['student']->id,
        );

        $note = BehaviorNote::query()->where('ai_task_id', $taskId)->firstOrFail();
        expect($note->text)->toBe($text)
            ->and($note->kind->value)->toBe('praise')
            ->and(TchReport::query()->count())->toBe(0)
            ->and(BehaviorNote::query()->count())->toBe(1);
    });
});

it('creates no domain row and no credit charge when the teacher rejects', function (): void {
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
            ->and(BehaviorNote::query()->count())->toBe(0);
    });
    expect(DB::table('bil_credit_entries')->where('entry_type', 'consume')->where('reference_id', $taskId)->count())->toBe(0);
});

it('refuses soc_posts while that table is absent', function (): void {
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

/** @param array{school: School, student: User, actor: User, topic: KbTopic} $fixture */
function dictate(array $fixture, string $sessionId, string $transcript): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId, $transcript): string {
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
}
