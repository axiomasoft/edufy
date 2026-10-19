<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Journal\Contracts\JournalException;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\Submission;
use SchoolOrg\Contracts\JournalSubjectReader;

final readonly class ResolveSubmissionTerm
{
    public function __construct(private JournalSubjectReader $subjects) {}

    public function resolve(Assignment $assignment, Submission $submission): string
    {
        if (is_string($assignment->term_id) && $submission->term_id === $assignment->term_id) {
            return $assignment->term_id;
        }
        if ($assignment->term_id !== null || $submission->term_id !== null) {
            throw new JournalException('Сдача и задание должны хранить один учебный период.');
        }
        $date = $assignment->class_session_id === null
            ? now()->toDateString()
            : ClassSession::query()->findOrFail($assignment->class_session_id)->date->format('Y-m-d');
        $terms = $this->subjects->resolveTerms(subjectId: $assignment->classSubjectId(), date: $date);
        $term = $terms->term();
        if (! $terms->isUnambiguous() || $term === null) {
            throw new JournalException('Для выдачи задания должен существовать ровно один применимый учебный период.');
        }
        $termId = $term->id;
        Assignment::query()->whereKey($assignment->id)->update(['term_id' => $termId]);
        Submission::query()->whereKey($submission->id)->update(['term_id' => $termId]);

        return $termId;
    }
}
