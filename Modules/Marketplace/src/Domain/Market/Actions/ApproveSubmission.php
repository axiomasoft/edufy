<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Application\Run\ComposeCourseTransition;
use Marketplace\Domain\Market\Models\MktSubmission;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class ApproveSubmission
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private ComposeCourseTransition $compose,
    ) {}

    public function handle(string $submissionId, string $actorId): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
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
        MktSubmission::query()->whereKey($submissionId)->update([
            'reviewed_by' => is_string($actorId) ? $actorId : null,
            'resolved_at' => now(),
        ]);
        $this->compose->publish(listingId: $listingId, submissionId: $submissionId);

        return null;
    }
}
