<?php

declare(strict_types=1);

namespace Marketplace\Application\Run;

use Platform\Contracts\StateMachinePort;

/** Вложенный fire разрешён платформой только из Application\Run. */
final readonly class ComposeCourseTransition
{
    public function __construct(private StateMachinePort $machines) {}

    public function publish(string $listingId, string $submissionId): string
    {
        return $this->machines->fire(
            edge: 'course.publish',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: null,
            payload: ['_approving_submission_id' => $submissionId],
        );
    }

    public function returnToDraft(string $listingId, string $submissionId): string
    {
        return $this->machines->fire(
            edge: 'course.return_to_draft',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: null,
            payload: ['_closing_submission_id' => $submissionId],
        );
    }
}
