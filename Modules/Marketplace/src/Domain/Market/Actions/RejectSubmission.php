<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Application\Run\ComposeCourseTransition;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\MarketNotice;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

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
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.rejectsubmission.handle');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'course.reject',
            subjectType: 'mkt_submission',
            subjectId: $submissionId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId, 'review_notes' => $notes],
        ));
    }

    public function requestChanges(string $submissionId, string $actorId, string $notes): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.rejectsubmission.requestChanges');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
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
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.rejectsubmission.rejected');
        if (is_string($submissionId) && is_string($listingId)) {
            MktSubmission::query()->whereKey($submissionId)->update(['resolved_at' => now()]);
            \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->compose, ComposeCourseTransition::class)->returnToDraft(listingId: $listingId, submissionId: $submissionId);
            \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->notice, \Marketplace\Domain\Market\Services\MarketNotice::class)->authorStatus(listingId: $listingId, status: 'rejected');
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
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.rejectsubmission.notes');
        if (is_string($submissionId)) {
            MktSubmission::query()->whereKey($submissionId)->update([
                'review_notes' => is_string($notes) ? $notes : null,
                'reviewed_by' => is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null,
            ]);
        }

        return null;
    }
}
