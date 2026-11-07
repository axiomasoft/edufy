<?php

declare(strict_types=1);

namespace Journal\Contracts\HomeworkDecision;

final readonly class HomeworkTeacherDecisionReceipt
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $submissionId,
        public string $assignmentId,
        public string $studentId,
        public string $actorId,
        public string $aiTaskId,
        public string $actionId,
        public string $operationId,
        public string $stage,
        public string $decisionKind,
        public bool $h07PredicateQualified,
        public bool $officialMarkRecorded,
        public ?string $officialMarkId = null,
        public ?string $officialMarkValue = null,
        public ?string $teacherFeedback = null,
        public bool $replayed = false,
        public bool $recoveredFromLostCommit = false,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
