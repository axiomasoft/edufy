<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Application\Run\ComposeCourseTransition;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\MarketNotice;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class RejectSubmission
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private ComposeCourseTransition $compose,
        private MarketNotice $notice,
    ) {}

    public function handle(string $submissionId, string $actorId, string $notes): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
            edge: 'course.reject',
            subjectType: 'mkt_submission',
            subjectId: $submissionId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId, 'review_notes' => $notes],
        ));
    }

    public function requestChanges(string $submissionId, string $actorId, string $notes): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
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
        if (is_string($submissionId) && is_string($listingId)) {
            MktSubmission::query()->whereKey($submissionId)->update(['resolved_at' => now()]);
            $this->compose->returnToDraft(listingId: $listingId, submissionId: $submissionId);
            $this->notice->authorStatus(listingId: $listingId, status: 'rejected');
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
        if (is_string($submissionId)) {
            MktSubmission::query()->whereKey($submissionId)->update([
                'review_notes' => is_string($notes) ? $notes : null,
                'reviewed_by' => is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null,
            ]);
        }

        return null;
    }
}
