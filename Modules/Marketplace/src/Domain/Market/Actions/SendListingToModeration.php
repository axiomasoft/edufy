<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Application\Run\ComposeCourseTransition;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\MarketNotice;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class SendListingToModeration
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private MarketNotice $notice,
        private ComposeCourseTransition $compose,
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
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
            edge: 'course.resubmit',
            subjectType: 'mkt_submission',
            subjectId: $submissionId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }

    public function withdraw(string $submissionId, string $actorId): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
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
        $submission = MktSubmission::query()->create([
            'listing_id' => $listingId,
            'submitted_by' => $actorId,
            'status' => 'submitted',
        ]);
        $this->notice->moderators(subject: $submission->attributesToArray(), status: 'submitted');

        return null;
    }

    /** @param array<string, mixed> $subject */
    public function notifyModerators(array $subject): null
    {
        $this->notice->moderators(subject: $subject, status: 'submitted');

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
        MktSubmission::query()->whereKey($submissionId)->update(['resolved_at' => now()]);
        $this->compose->returnToDraft(listingId: $listingId, submissionId: $submissionId);

        return null;
    }

    private function fire(string $edge, string $listingId, string $actorId): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
            edge: $edge,
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }
}
