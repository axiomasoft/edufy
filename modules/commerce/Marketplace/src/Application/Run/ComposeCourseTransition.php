<?php

declare(strict_types=1);

namespace Marketplace\Application\Run;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

/** Вложенный fire разрешён платформой только из Application\Run. */
final readonly class ComposeCourseTransition
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    public function publish(string $listingId, string $submissionId): string
    {
        OwnerAdmission::require('commerce.application.run.composecoursetransition.publish');

        return OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'course.publish',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: null,
            payload: ['_approving_submission_id' => $submissionId],
        );
    }

    public function returnToDraft(string $listingId, string $submissionId): string
    {
        OwnerAdmission::require('commerce.application.run.composecoursetransition.returnToDraft');

        return OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'course.return_to_draft',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: null,
            payload: ['_closing_submission_id' => $submissionId],
        );
    }
}
