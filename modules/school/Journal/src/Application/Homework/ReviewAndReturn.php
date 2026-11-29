<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Journal\Application\HomeworkDecision\PersistHomeworkDecisionEffect;
use Journal\Domain\Models\Submission;
use Ramsey\Uuid\Uuid;

final readonly class ReviewAndReturn
{
    public function __construct(private PersistHomeworkDecisionEffect $effects) {}

    public function return(string $submissionId, string $actorId, string $value, ?string $feedback = null): void
    {
        $submission = Submission::query()->findOrFail($submissionId);
        $operation = Uuid::uuid5(Uuid::NAMESPACE_DNS, "jrn.review_and_return:{$submission->school_id}:{$submissionId}:{$submission->attempt}");
        $this->effects->persist(
            schoolId: $submission->school_id, submissionId: $submissionId, actorId: $actorId, aiTaskId: null,
            decisionOperationId: $operation->toString(), decisionKind: 'review_and_return',
            markValue: $value, teacherFeedback: $feedback, requiresArchive: true,
        );
    }
}
