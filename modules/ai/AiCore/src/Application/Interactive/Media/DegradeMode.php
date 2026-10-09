<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Media;

use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use LogicException;
use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class DegradeMode
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @return list<string> */
    public function forNetwork(string $sessionId, ?string $actorId = null): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.media.degrademode.forNetwork');
        $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
        $path = [];
        $current = $session->realtime_media_mode;
        if ($current !== null) {
            $path[] = $current->value;
        }

        for ($step = 0; $step < 3 && $current !== null && $current !== RealtimeMediaMode::AudioOnly; $step++) {
            $edge = MediaModeMachine::degradeEdge(from: $current);
            if ($edge === null) {
                throw new LogicException('У текущего медиа-режима нет соседней нижней ступени.');
            }

            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                edge: $edge,
                subjectType: 'ai_session_media',
                subjectId: $sessionId,
                actorId: $actorId,
            );
            $session->refresh();
            $current = $session->realtime_media_mode;
            if ($current === null) {
                throw new LogicException('Деградация не сохранила медиа-режим.');
            }
            $path[] = $current->value;
        }

        return $path;
    }
}
