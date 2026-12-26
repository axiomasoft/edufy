<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Application\Run\ComposeCourseTransition;
use Marketplace\Domain\Market\Models\MktSubmission;

final readonly class ApproveSubmission
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private ComposeCourseTransition|false|null $compose = null,
    ) {}

    public function handle(string $submissionId, string $actorId): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.approvesubmission.handle', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: 'course.approve',
            subjectType: 'mkt_submission',
            subjectId: $submissionId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function recorded(array $subject, array $payload): null
    {
        $submissionId = $subject['id'] ?? null;
        $listingId = $subject['listing_id'] ?? null;
        $actorId = $payload['_actor_id'] ?? null;
        if (! is_string($submissionId) || ! is_string($listingId)) {
            return null;
        }
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.approvesubmission.recorded', 'commerce');
        MktSubmission::query()->whereKey($submissionId)->update([
            'reviewed_by' => is_string($actorId) ? $actorId : null,
            'resolved_at' => now(),
        ]);
        RuntimeOwnerAdmission::resolveCollaborator($this->compose, ComposeCourseTransition::class)->publish(listingId: $listingId, submissionId: $submissionId);

        return null;
    }
}
