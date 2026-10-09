<?php

declare(strict_types=1);

namespace Marketplace\Application\Run;

use Edufy\Kernel\StateMachine\StateMachinePort;

/** Вложенный fire разрешён платформой только из Application\Run. */
final readonly class ComposeCourseTransition
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    public function publish(string $listingId, string $submissionId): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.application.run.composecoursetransition.publish');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'course.publish',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: null,
            payload: ['_approving_submission_id' => $submissionId],
        );
    }

    public function returnToDraft(string $listingId, string $submissionId): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.application.run.composecoursetransition.returnToDraft');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'course.return_to_draft',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: null,
            payload: ['_closing_submission_id' => $submissionId],
        );
    }
}
