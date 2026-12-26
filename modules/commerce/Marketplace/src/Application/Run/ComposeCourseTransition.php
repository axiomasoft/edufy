<?php

declare(strict_types=1);

namespace Marketplace\Application\Run;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

/** Вложенный fire разрешён платформой только из Application\Run. */
final readonly class ComposeCourseTransition
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    public function publish(string $listingId, string $submissionId): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.run.composecoursetransition.publish', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: 'course.publish',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: null,
            payload: ['_approving_submission_id' => $submissionId],
        );
    }

    public function returnToDraft(string $listingId, string $submissionId): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.run.composecoursetransition.returnToDraft', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: 'course.return_to_draft',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: null,
            payload: ['_closing_submission_id' => $submissionId],
        );
    }
}
