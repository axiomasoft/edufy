<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Media\DegradeMode;
use AiCore\Application\Interactive\Media\ResolveStartMode;
use AiCore\Application\Interactive\Media\UpgradeMode;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Contracts\LibrarySegment;
use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Contracts\TopicRef;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Exceptions\AvatarModeUnavailable;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\LocalAuditRow;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use LogicException;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->seed(AiAgentsSeeder::class);
    app(EnsureTaskPartitions::class)->execute();
    config(['aicore.llm.driver' => 'fake']);
});

afterEach(fn () => app(TenantContext::class)->clear());

/** @return array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef} */
function mediaLadderFixture(): array
{
    $school = SchoolRef::create();
    $student = UserRef::create();
    $actor = UserRef::create();
    $topic = InteractiveWorld::world()->topic();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $actor): void {
        InteractiveWorld::world()->enroll($school->id, $student->id);
        InteractiveWorld::world()->consent(actorId: $actor->id, studentId: $student->id, schoolId: $school->id, type: 'personal_data', granted: true);
    });

    return compact('school', 'student', 'actor', 'topic');
}

/** @param array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef} $fixture */
function mediaLadderStart(array $fixture): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): string => app(StartSession::class)->execute(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
        topicKey: $fixture['topic']->topicKey,
        actorId: $fixture['actor']->id,
    ));
}

/** Input supplied by the Content owner; deterministic selection is tested in ContentStudio's LibrarySegmentSelectionTest. */
function mediaLadderSelectedClip(TopicRef $topic): LibrarySegment
{
    $segment = new LibrarySegment(
        assetId: (string) Str::uuid7(),
        moduleId: (string) Str::uuid7(),
        topicId: $topic->id,
        storageRef: 'content-owner/selected-clip',
        durationSeconds: 60,
    );
    InteractiveWorld::world()->segment($segment);

    return $segment;
}

/** @param array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef} $fixture */
function mediaLadderPreferHybrid(array $fixture): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($fixture): void {
        InteractiveWorld::world()->consent(actorId: $fixture['actor']->id, studentId: $fixture['student']->id, schoolId: null, type: 'ai_video_biometric', granted: true);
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
        mediaLadderSelectedClip($fixture['topic']);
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
        mediaLadderSelectedClip($fixture['topic']);
        $sessionId = mediaLadderStart($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
            expect(AiSession::query()->findOrFail($sessionId)->realtime_media_mode)->toBe(RealtimeMediaMode::LibraryAssist);

            $path = app(DegradeMode::class)->forNetwork(sessionId: $sessionId, actorId: $fixture['actor']->id);
            $session = AiSession::query()->findOrFail($sessionId);
            $actions = LocalAuditRow::query()->where('object_id', $sessionId)->orderBy('id')->pluck('action')->all();

            expect($path)->toBe(['library_assist', 'audio_only'])
                ->and($session->realtime_media_mode)->toBe(RealtimeMediaMode::AudioOnly)
                ->and($session->status)->toBe(AiSessionStatus::Active)
                ->and($actions)->toContain('media.drop_to_audio');
        });
    });

    it('walks adjacent visual steps when an avatar adapter is available', function (): void {
        mediaLadderAllowAvatar();
        $fixture = mediaLadderFixture();
        mediaLadderSelectedClip($fixture['topic']);
        mediaLadderPreferHybrid($fixture);
        $sessionId = mediaLadderStart($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
            $path = app(DegradeMode::class)->forNetwork(sessionId: $sessionId, actorId: $fixture['actor']->id);
            $actions = LocalAuditRow::query()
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

        mediaLadderSelectedClip($fixture['topic']);

        $mode = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): RealtimeMediaMode => app(UpgradeMode::class)->restore(sessionId: $sessionId, actorId: $fixture['actor']->id));

        expect($mode)->toBe(RealtimeMediaMode::LibraryAssist);
    });

    it('caps a session without biometric consent at library_assist', function (): void {
        mediaLadderAllowAvatar();
        $fixture = mediaLadderFixture();
        mediaLadderSelectedClip($fixture['topic']);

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
        mediaLadderSelectedClip($fixture['topic']);
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($fixture): void {
            InteractiveWorld::world()->consent(actorId: $fixture['actor']->id, studentId: $fixture['student']->id, schoolId: null, type: 'ai_video_biometric', granted: true);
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
        $other = InteractiveWorld::world()->topic();
        $foreign = mediaLadderSelectedClip($other);

        $sessionId = mediaLadderStart($fixture);
        $segment = app(LibrarySegmentPort::class)->resolveForTopic(topicId: $fixture['topic']->id);
        $mode = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): ?RealtimeMediaMode => AiSession::query()->findOrFail($sessionId)->realtime_media_mode);

        expect($mode)->toBe(RealtimeMediaMode::AudioOnly)
            ->and($segment)->toBeNull()
            ->and(app(LibrarySegmentPort::class)->resolveForTopic(topicId: $other->id)?->assetId)->toBe($foreign->assetId);
    });

    // Producer ordering moved to ContentStudio/tests/Feature/Library/LibrarySegmentSelectionTest.php (actual owner case).

    it('resolves the consent ceiling before the requested variant', function (): void {
        $fixture = mediaLadderFixture();

        $ceiling = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): RealtimeMediaMode => app(ResolveStartMode::class)->consentCeiling(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
        ));

        expect($ceiling)->toBe(RealtimeMediaMode::LibraryAssist);
    });
});
