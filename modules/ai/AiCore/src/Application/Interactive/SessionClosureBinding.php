<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Models\AiSession;
use LogicException;

/** Local immutable correlation, never a grant from a payload actor. */
final class SessionClosureBinding
{
    public static function request(AiSession $session): AgentRunRequest
    {
        $body = $session->closure_request ?? throw new LogicException('Session closure request is not prepared.');
        $request = new AgentRunRequest(...$body);
        $snapshot = $session->closure_snapshot;
        if ($request->operationId !== $session->closure_operation_id || $request->operationId === null
            || $request->schoolId !== $session->school_id || $request->studentId !== $session->student_id
            || $request->initiatedBy === null || $request->initiatedBy !== $session->initiated_by
            || $request->subjectType !== 'ai_session' || $request->subjectId !== $session->id || $request->externalSessionId !== $session->id
            || ($snapshot['student_id'] ?? null) !== $session->student_id || ($snapshot['school_id'] ?? null) !== $session->school_id
            || ($snapshot['initiated_by'] ?? null) !== $session->initiated_by || ($snapshot['status'] ?? null) !== $session->status->value
            || ($request->input['session_id'] ?? null) !== $session->id
            || $request->agentCode !== ($snapshot['agent_code'] ?? null)
            || ($request->input['aggregate'] ?? null) !== ($snapshot['aggregate'] ?? null)
            || ($request->input['media_cost'] ?? null) !== ($snapshot['media_cost'] ?? null)) {
            throw new LogicException('Session closure request does not match its retained custody.');
        }

        return $request;
    }

    public static function assertTask(AiSession $session, AiTask $task): void
    {
        $request = self::request($session);
        if ($task->operation_id !== $request->operationId || $task->request_hash !== $request->requestHash()
            || $task->school_id !== $session->school_id || $task->student_id !== $session->student_id
            || $task->initiated_by !== $session->initiated_by || $task->subject_type !== 'ai_session'
            || $task->subject_id !== $session->id || $task->external_session_id !== $session->id
            || $task->agent_code !== $request->agentCode) {
            throw new LogicException('Session closure task does not match its retained request.');
        }
    }
}
