<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Application\Run\ComposeCourseTransition;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\MarketNotice;

final readonly class RejectSubmission
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private ComposeCourseTransition|false|null $compose = null,
        private MarketNotice|false|null $notice = null,
    ) {}

    public function handle(string $submissionId, string $actorId, string $notes): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.rejectsubmission.handle', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: 'course.reject',
            subjectType: 'mkt_submission',
            subjectId: $submissionId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId, 'review_notes' => $notes],
        ));
    }

    public function requestChanges(string $submissionId, string $actorId, string $notes): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.rejectsubmission.requestChanges', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: 'course.request_changes',
            subjectType: 'mkt_submission',
            subjectId: $submissionId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId, 'review_notes' => $notes],
        ));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function rejected(array $subject, array $payload): null
    {
        $this->notes(subject: $subject, payload: $payload);
        $submissionId = $subject['id'] ?? null;
        $listingId = $subject['listing_id'] ?? null;
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.rejectsubmission.rejected', 'commerce');
        if (is_string($submissionId) && is_string($listingId)) {
            MktSubmission::query()->whereKey($submissionId)->update(['resolved_at' => now()]);
            RuntimeOwnerAdmission::resolveCollaborator($this->compose, ComposeCourseTransition::class)->returnToDraft(listingId: $listingId, submissionId: $submissionId);
            RuntimeOwnerAdmission::resolveCollaborator($this->notice, MarketNotice::class)->authorStatus(listingId: $listingId, status: 'rejected');
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function notes(array $subject, array $payload): null
    {
        $submissionId = $subject['id'] ?? null;
        $notes = $payload['review_notes'] ?? null;
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.rejectsubmission.notes', 'commerce');
        if (is_string($submissionId)) {
            MktSubmission::query()->whereKey($submissionId)->update([
                'review_notes' => is_string($notes) ? $notes : null,
                'reviewed_by' => is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null,
            ]);
        }

        return null;
    }
}
