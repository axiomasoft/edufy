<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Media\DegradeMode;
use AiCore\Application\Interactive\Media\ResolveStartMode;
use AiCore\Application\Interactive\Media\UpgradeMode;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Exceptions\AvatarModeUnavailable;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Contingent\Domain\Models\SchoolEnrollment;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\AuditLog;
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
function mediaLadderFixture(): array
{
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

    return compact('school', 'student', 'actor', 'topic');
}

/** @param array{school: School, student: User, actor: User, topic: KbTopic} $fixture */
function mediaLadderStart(array $fixture): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): string => app(StartSession::class)->execute(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
        topicKey: $fixture['topic']->topic_key,
        actorId: $fixture['actor']->id,
    ));
}

function mediaLadderPublishClip(KbTopic $topic, User $author, int $sequence = 1): VidAsset
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($topic, $author, $sequence): VidAsset {
        $entry = KbEntry::factory()->create(['topic_id' => $topic->id, 'created_by' => $author->id]);
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
        $module = CntModule::factory()->create([
            'course_id' => $course->id,
            'sequence' => $sequence,
            'status' => ContentModuleStatus::Published->value,
            'age_rating' => AgeRating::cases()[0]->value,
            'age_rating_basis' => 'library segment fixture',
            'production_manifest' => ['schema_version' => 1],
        ]);

        $agent = AiAgent::query()->where('code', AgentCode::Tutor->value)->firstOrFail();
        $task = AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => $agent->code,
        ]);
        $job = VidGenerationJob::factory()->create([
            'module_id' => $module->id,
            'ai_task_id' => $task->id,
        ]);

        return VidAsset::factory()->create([
            'module_id' => $module->id,
            'generation_job_id' => $job->id,
            'asset_type' => VidAssetType::VideoClip->value,
        ]);
    });
}

/** @param array{school: School, student: User, actor: User, topic: KbTopic} $fixture */
function mediaLadderPreferHybrid(array $fixture): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($fixture): void {
        Consent::factory()->create([
            'parent_id' => $fixture['actor']->id,
            'student_id' => $fixture['student']->id,
            'school_id' => null,
            'type' => 'ai_video_biometric',
            'granted' => true,
        ]);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        app(SettingsPort::class)->put(
            key: 'realtime_tutor.default_variant',
            level: 'school',
            scopeId: $fixture['school']->id,
            value: RealtimeMediaMode::Hybrid->value,
        );
    });
}

function mediaLadderAllowAvatar(): void
{
    app()->instance(AvatarAdapterCatalog::class, new class implements AvatarAdapterCatalog
    {
        public function available(): bool
        {
            return true;
        }
    });
}

describe('media ladder', function (): void {
    it('keeps only adjacent edges in the topology', function (): void {
        $edges = MediaModeMachine::topology();

        expect($edges)->toHaveCount(6);
        foreach ($edges as $edge) {
            $from = RealtimeMediaMode::from($edge['from']);
            $to = RealtimeMediaMode::from($edge['to']);
            expect(abs($from->rank() - $to->rank()))->toBe(1);
        }

        $pairs = array_map(fn (array $edge): string => $edge['from'].'>'.$edge['to'], $edges);
        expect($pairs)->not->toContain('hybrid>audio_only', 'audio_only>hybrid');
    });

    it('fires the six adjacent edges and rejects jumps that are not in the topology', function (): void {
        mediaLadderAllowAvatar();
        $fixture = mediaLadderFixture();
        mediaLadderPublishClip($fixture['topic'], $fixture['actor']);
        mediaLadderPreferHybrid($fixture);
        $sessionId = mediaLadderStart($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
            expect(AiSession::query()->findOrFail($sessionId)->realtime_media_mode)->toBe(RealtimeMediaMode::Hybrid);

            foreach ([
                'media.drop_to_avatar',
                'media.drop_to_library',
                'media.drop_to_audio',
                'media.raise_to_library',
                'media.raise_to_avatar',
                'media.raise_to_hybrid',
            ] as $name) {
                $edge = collect(MediaModeMachine::topology())->firstWhere('name', $name);
                $target = app(StateMachinePort::class)->fire(
                    edge: $name,
                    subjectType: 'ai_session_media',
                    subjectId: $sessionId,
                    actorId: $fixture['actor']->id,
                );
                expect($target)->toBe($edge['to']);
            }

            expect(fn () => app(StateMachinePort::class)->fire(
                edge: 'media.jump_down',
                subjectType: 'ai_session_media',
                subjectId: $sessionId,
                actorId: $fixture['actor']->id,
            ))->toThrow(LogicException::class, 'не зарегистрировано');

            expect(fn () => app(StateMachinePort::class)->fire(
                edge: 'media.jump_up',
                subjectType: 'ai_session_media',
                subjectId: $sessionId,
                actorId: $fixture['actor']->id,
            ))->toThrow(LogicException::class, 'не зарегистрировано');
        });
    });

    it('drops the visual layer on network loss and keeps the session audible', function (): void {
        $fixture = mediaLadderFixture();
        mediaLadderPublishClip($fixture['topic'], $fixture['actor']);
        $sessionId = mediaLadderStart($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
            expect(AiSession::query()->findOrFail($sessionId)->realtime_media_mode)->toBe(RealtimeMediaMode::LibraryAssist);

            $path = app(DegradeMode::class)->forNetwork(sessionId: $sessionId, actorId: $fixture['actor']->id);
            $session = AiSession::query()->findOrFail($sessionId);
            $actions = AuditLog::query()->where('object_id', $sessionId)->orderBy('id')->pluck('action')->all();

            expect($path)->toBe(['library_assist', 'audio_only'])
                ->and($session->realtime_media_mode)->toBe(RealtimeMediaMode::AudioOnly)
                ->and($session->status)->toBe(AiSessionStatus::Active)
                ->and($actions)->toContain('media.drop_to_audio');
        });
    });

    it('walks adjacent visual steps when an avatar adapter is available', function (): void {
        mediaLadderAllowAvatar();
        $fixture = mediaLadderFixture();
        mediaLadderPublishClip($fixture['topic'], $fixture['actor']);
        mediaLadderPreferHybrid($fixture);
        $sessionId = mediaLadderStart($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
            $path = app(DegradeMode::class)->forNetwork(sessionId: $sessionId, actorId: $fixture['actor']->id);
            $actions = AuditLog::query()
                ->where('object_id', $sessionId)
                ->orderBy('id')
                ->pluck('action')
                ->all();

            expect($path)->toBe(['hybrid', 'avatar_stream', 'library_assist', 'audio_only'])
                ->and(AiSession::query()->findOrFail($sessionId)->status)->toBe(AiSessionStatus::Active)
                ->and(array_values(array_intersect(
                    ['media.drop_to_avatar', 'media.drop_to_library', 'media.drop_to_audio'],
                    $actions,
                )))->toBe(['media.drop_to_avatar', 'media.drop_to_library', 'media.drop_to_audio']);
        });
    });

    it('upgrades one step when the library segment is available again', function (): void {
        $fixture = mediaLadderFixture();
        $sessionId = mediaLadderStart($fixture);
        $started = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): ?RealtimeMediaMode => AiSession::query()->findOrFail($sessionId)->realtime_media_mode);
        expect($started)->toBe(RealtimeMediaMode::AudioOnly);

        mediaLadderPublishClip($fixture['topic'], $fixture['actor']);

        $mode = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): RealtimeMediaMode => app(UpgradeMode::class)->restore(sessionId: $sessionId, actorId: $fixture['actor']->id));

        expect($mode)->toBe(RealtimeMediaMode::LibraryAssist);
    });

    it('caps a session without biometric consent at library_assist', function (): void {
        mediaLadderAllowAvatar();
        $fixture = mediaLadderFixture();
        mediaLadderPublishClip($fixture['topic'], $fixture['actor']);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
            app(SettingsPort::class)->put(
                key: 'realtime_tutor.default_variant',
                level: 'school',
                scopeId: $fixture['school']->id,
                value: 'hybrid',
            );
        });

        $sessionId = mediaLadderStart($fixture);
        $mode = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): ?RealtimeMediaMode => AiSession::query()->findOrFail($sessionId)->realtime_media_mode);

        expect($mode)->toBe(RealtimeMediaMode::LibraryAssist)
            ->and(app(AvatarAdapterCatalog::class)->available())->toBeTrue();
    });

    it('refuses avatar_stream when no avatar adapter is registered', function (): void {
        $fixture = mediaLadderFixture();
        mediaLadderPublishClip($fixture['topic'], $fixture['actor']);
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($fixture): void {
            Consent::factory()->create([
                'parent_id' => $fixture['actor']->id,
                'student_id' => $fixture['student']->id,
                'school_id' => null,
                'type' => 'ai_video_biometric',
                'granted' => true,
            ]);
        });
        $sessionId = mediaLadderStart($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
            expect(AiSession::query()->findOrFail($sessionId)->realtime_media_mode)->toBe(RealtimeMediaMode::LibraryAssist)
                ->and(fn () => app(UpgradeMode::class)->restore(sessionId: $sessionId, actorId: $fixture['actor']->id))
                ->toThrow(AvatarModeUnavailable::class)
                ->and(AiSession::query()->findOrFail($sessionId)->realtime_media_mode)->toBe(RealtimeMediaMode::LibraryAssist)
                ->and(app(AvatarAdapterCatalog::class)->available())->toBeFalse();
        });
    });

    it('degrades to audio_only when the topic has no published clip and ignores other topics', function (): void {
        $fixture = mediaLadderFixture();
        $other = KbTopic::factory()->create();
        $foreign = mediaLadderPublishClip($other, $fixture['actor']);

        $sessionId = mediaLadderStart($fixture);
        $segment = app(LibrarySegmentPort::class)->resolveForTopic(topicId: $fixture['topic']->id);
        $mode = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): ?RealtimeMediaMode => AiSession::query()->findOrFail($sessionId)->realtime_media_mode);

        expect($mode)->toBe(RealtimeMediaMode::AudioOnly)
            ->and($segment)->toBeNull()
            ->and(app(LibrarySegmentPort::class)->resolveForTopic(topicId: $other->id)?->assetId)->toBe($foreign->id);
    });

    it('picks the published clip deterministically by module sequence', function (): void {
        $fixture = mediaLadderFixture();
        $later = mediaLadderPublishClip($fixture['topic'], $fixture['actor'], sequence: 2);
        $first = mediaLadderPublishClip($fixture['topic'], $fixture['actor'], sequence: 1);

        $segment = app(LibrarySegmentPort::class)->resolveForTopic(topicId: $fixture['topic']->id);

        expect($segment?->assetId)->toBe($first->id)
            ->and($segment?->assetId)->not->toBe($later->id);
    });

    it('resolves the consent ceiling before the requested variant', function (): void {
        $fixture = mediaLadderFixture();

        $ceiling = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): RealtimeMediaMode => app(ResolveStartMode::class)->consentCeiling(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
        ));

        expect($ceiling)->toBe(RealtimeMediaMode::LibraryAssist);
    });
});
