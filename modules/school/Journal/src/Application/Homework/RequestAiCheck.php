<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\AiCheckPort;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Journal\Policies\JournalPolicy;

final readonly class RequestAiCheck
{
    public function __construct(
        private AiCheckPort $ai,
        private SettingsPort $settings,
        private AuditPort $audit,
        private JournalPolicy $policy,
    ) {}

    public function request(string $submissionId, string $actorId): void
    {
        $submission = Submission::query()->whereKey($submissionId)->firstOrFail();
        $assignment = Assignment::query()->findOrFail($submission->assignment_id);
        $this->policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());
        if (! in_array($submission->status->value, ['submitted', 'ai_checked'], true)) {
            throw new JournalException('AI-проверка доступна только для сданной работы.');
        }
        $mode = $this->settings->resolve(key: 'ai.homework_check_mode', scopeIds: ['school' => $assignment->school_id, 'class_subject' => $assignment->classSubjectId()]);
        if ($mode !== 'on_teacher_request') {
            throw new JournalException('Ручной запрос AI разрешён только в режиме on_teacher_request.');
        }
        try {
            $this->ai->request(submissionId: $submissionId, actorId: $actorId);
        } catch (JournalException|CapabilityUnavailable $exception) {
            // C1.1: an unavailable ai owner (CapabilityUnavailable, before any SQL/IO) degrades like a refused check.
            $this->audit->write(new AuditRecord(
                action: 'journal.homework.ai_unavailable',
                actorId: $actorId,
                schoolId: $submission->school_id,
                objectType: 'submission',
                objectId: $submission->id,
                payload: ['mode' => $mode, 'reason' => $exception->getMessage()],
            ));

            throw $exception;
        }
    }
}
