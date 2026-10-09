<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Application\Run\ComposeCourseTransition;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\MarketNotice;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class SendListingToModeration
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private MarketNotice|false|null $notice = null,
        private ComposeCourseTransition|false|null $compose = null,
    ) {}

    public function handle(string $listingId, string $actorId): string
    {
        return $this->fire(edge: 'course.send_to_moderation', listingId: $listingId, actorId: $actorId);
    }

    public function submitUpdate(string $listingId, string $actorId): string
    {
        return $this->fire(edge: 'course.submit_update', listingId: $listingId, actorId: $actorId);
    }

    public function resubmit(string $submissionId, string $actorId): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.sendlistingtomoderation.resubmit');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'course.resubmit',
            subjectType: 'mkt_submission',
            subjectId: $submissionId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }

    public function withdraw(string $submissionId, string $actorId): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.sendlistingtomoderation.withdraw');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'course.withdraw_submission',
            subjectType: 'mkt_submission',
            subjectId: $submissionId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function openSubmission(array $subject, ?string $actorId): null
    {
        $listingId = $subject['id'] ?? null;
        if (! is_string($listingId) || ! is_string($actorId)) {
            return null;
        }
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.sendlistingtomoderation.openSubmission');
        $submission = MktSubmission::query()->create([
            'listing_id' => $listingId,
            'submitted_by' => $actorId,
            'status' => 'submitted',
        ]);
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->notice, \Marketplace\Domain\Market\Services\MarketNotice::class)->moderators(subject: $submission->attributesToArray(), status: 'submitted');

        return null;
    }

    /** @param array<string, mixed> $subject */
    public function notifyModerators(array $subject): null
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->notice, \Marketplace\Domain\Market\Services\MarketNotice::class)->moderators(subject: $subject, status: 'submitted');

        return null;
    }

    /** @param array<string, mixed> $subject */
    public function withdrawRecorded(array $subject): null
    {
        $submissionId = $subject['id'] ?? null;
        $listingId = $subject['listing_id'] ?? null;
        if (! is_string($submissionId) || ! is_string($listingId)) {
            return null;
        }
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.sendlistingtomoderation.withdrawRecorded');
        MktSubmission::query()->whereKey($submissionId)->update(['resolved_at' => now()]);
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->compose, ComposeCourseTransition::class)->returnToDraft(listingId: $listingId, submissionId: $submissionId);

        return null;
    }

    private function fire(string $edge, string $listingId, string $actorId): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.sendlistingtomoderation.fire');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: $edge,
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }
}
