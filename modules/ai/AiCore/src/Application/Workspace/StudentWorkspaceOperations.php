<?php

declare(strict_types=1);

namespace AiCore\Application\Workspace;

/** Shared operation map for student workspace endpoints, accessible to both Infrastructure and Presentation. */
final class StudentWorkspaceOperations
{
    /** @var array<string, array{string, bool}> */
    public const array OPERATIONS = [
        'learning-sessions/list' => ['listSessions', false],
        'learning-sessions/create' => ['createSession', true],
        'learning-sessions/read' => ['readSession', false],
        'learning-sessions/update-context' => ['updateContext', true],
        'learning-sessions/reconcile' => ['reconcileSession', false],
        'learning-sessions/continue' => ['continueSession', true],
        'learning-sessions/handoff' => ['handoff', true],
        'learning-sessions/handoff-status' => ['handoffStatus', false],
        'turns/list' => ['listTurns', false],
        'turns/status' => ['turnStatus', false],
        'turns/continue' => ['continueTurns', true],
        'voice/utterance' => ['utterance', true],
        'voice/playout' => ['playout', true],
        'voice/revoke' => ['revoke', true],
        'voice/transcript' => ['transcript', false],
    ];
}
