<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class ResolveSubjectScope
{
    public function resolve(AgentRunRequest $request, AgentDefinition $definition): ResolvedSubjectScope
    {
        if ($request->subjectType !== null && ! in_array($request->subjectType, $definition->subjectTypes, true) && $definition->subjectTypes !== []) {
            throw ValidationException::withMessages([
                'subject_type' => ["Агент {$definition->code} не поддерживает subject_type {$request->subjectType}."],
            ]);
        }

        if ($request->subjectId === null) {
            if ($request->subjectType !== null) {
                throw ValidationException::withMessages(['subject_id' => ['subject_id обязателен при указанном subject_type.']]);
            }

            return new ResolvedSubjectScope(
                schoolId: $request->schoolId,
                studentId: $request->studentId,
                subjectType: null,
                subjectId: null,
            );
        }

        if ($request->subjectType === null) {
            throw ValidationException::withMessages(['subject_type' => ['subject_type обязателен при указанном subject_id.']]);
        }

        if ($request->subjectType === 'ai_session' && $request->externalSessionId !== null && $request->externalSessionId !== $request->subjectId) {
            throw ValidationException::withMessages(['external_session_id' => ['Run session correlation does not match its owning session.']]);
        }

        if (in_array($request->subjectType, ['jrn_submissions', 'mkt_submissions', 'msg_messages', 'mod_reports', 'soc_posts', 'lsn_lessons', 'vid_scenes', 'cnt_modules'], true)) {
            return new ResolvedSubjectScope(
                schoolId: $request->schoolId,
                studentId: $request->studentId,
                subjectType: $request->subjectType,
                subjectId: $request->subjectId,
            );
        }

        [$schoolId, $studentId] = $this->lookupOwnedSubject(
            subjectType: $request->subjectType,
            subjectId: $request->subjectId,
        );

        if ($schoolId !== $request->schoolId) {
            throw ValidationException::withMessages(['school_id' => ['Subject не принадлежит заявленной школе.']]);
        }

        if ($request->studentId !== null && $studentId !== null && $request->studentId !== $studentId) {
            throw ValidationException::withMessages(['student_id' => ['Subject не принадлежит заявленному ученику.']]);
        }

        return new ResolvedSubjectScope(
            schoolId: $schoolId,
            studentId: $request->studentId ?? $studentId,
            subjectType: $request->subjectType,
            subjectId: $request->subjectId,
        );
    }

    /** @return array{0: string, 1: ?string} */
    private function lookupOwnedSubject(string $subjectType, string $subjectId): array
    {
        RuntimeOwnerAdmission::requireFor('ai.application.run.resolvesubjectscope.lookupOwnedSubject', 'ai');
        $row = match ($subjectType) {
            'ai_session' => AiSession::query()->whereKey($subjectId)->first(['school_id', 'student_id']),
            'ai_recommendations' => DB::table('ai_recommendations')->where('id', $subjectId)->first(['school_id', 'student_id']),
            'ai_lesson_summaries' => DB::table('ai_lesson_summaries')->where('id', $subjectId)->first(['school_id', 'student_id']),
            default => throw ValidationException::withMessages([
                'subject_type' => ["Scope для subject_type {$subjectType} ещё не зарегистрирован."],
            ]),
        };

        if ($row === null) {
            throw ValidationException::withMessages(['subject_id' => ['Subject не найден.']]);
        }

        $schoolId = $row->school_id ?? null;
        if (! is_string($schoolId) || $schoolId === '') {
            throw new LogicException('Subject scope must resolve school_id.');
        }

        $studentId = isset($row->student_id) && is_string($row->student_id) ? $row->student_id : null;

        return [$schoolId, $studentId];
    }
}
