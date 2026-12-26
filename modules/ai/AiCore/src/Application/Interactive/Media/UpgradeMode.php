<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Media;

use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class UpgradeMode
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private ResolveStartMode|false|null $startMode = null,
        private LibrarySegmentPort|false|null $library = null,
    ) {}

    public function restore(string $sessionId, ?string $actorId = null): RealtimeMediaMode
    {
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.media.upgrademode.restore', 'ai');
        $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
        $current = $session->realtime_media_mode;
        if ($current === null) {
            return RuntimeOwnerAdmission::resolveCollaborator($this->startMode, ResolveStartMode::class)->execute(
                studentId: $session->student_id,
                schoolId: (string) $session->school_id,
                topicId: $session->kb_topic_id,
            );
        }

        $edge = MediaModeMachine::upgradeEdge(from: $current);
        if ($edge === null) {
            return $current;
        }

        $target = $this->target($edge);
        $ceiling = RuntimeOwnerAdmission::resolveCollaborator($this->startMode, ResolveStartMode::class)->consentCeiling(
            studentId: $session->student_id,
            schoolId: (string) $session->school_id,
        );
        if ($target->rank() > $ceiling->rank()) {
            return $current;
        }

        if ($target === RealtimeMediaMode::LibraryAssist
            && ($session->kb_topic_id === null || RuntimeOwnerAdmission::resolveCollaborator($this->library, LibrarySegmentPort::class)->resolveForTopic(topicId: $session->kb_topic_id) === null)) {
            return $current;
        }

        RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: $edge,
            subjectType: 'ai_session_media',
            subjectId: $sessionId,
            actorId: $actorId,
        );

        return AiSession::query()->whereKey($sessionId)->firstOrFail()->realtime_media_mode ?? $current;
    }

    private function target(string $edge): RealtimeMediaMode
    {
        foreach (MediaModeMachine::topology() as $candidate) {
            if ($candidate['name'] === $edge) {
                return RealtimeMediaMode::from($candidate['to']);
            }
        }

        return RealtimeMediaMode::AudioOnly;
    }
}
