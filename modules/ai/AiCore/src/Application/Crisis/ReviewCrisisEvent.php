<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use AiCore\Application\Policies\CrisisEventPolicy;
use AiCore\Domain\Enums\CrisisReviewVerdict;
use AiCore\Domain\Models\AiCrisisEvent;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Collection;
use LogicException;

final readonly class ReviewCrisisEvent
{
    public function __construct(private CrisisEventPolicy|false|null $policy = null) {}

    /** @return Collection<int, AiCrisisEvent> */
    public function pendingQueue(int $limit = 100): Collection
    {
        RuntimeOwnerAdmission::requireFor('ai.application.crisis.reviewcrisisevent.pendingQueue', 'ai');

        return AiCrisisEvent::query()
            ->whereNull('reviewed_at')
            ->orderBy('detected_at')
            ->limit($limit)
            ->get();
    }

    public function execute(string $eventId, string $reviewerId, CrisisReviewVerdict $verdict, ?string $notes = null): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.crisis.reviewcrisisevent.execute', 'ai');
        $event = AiCrisisEvent::query()->whereKey($eventId)->firstOrFail();
        if (! RuntimeOwnerAdmission::resolveCollaborator($this->policy, CrisisEventPolicy::class)->review(actorId: $reviewerId, event: $event)) {
            throw new LogicException('Недостаточно прав для разбора кризис-события.');
        }

        $event->update([
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
            'review_verdict' => $verdict,
            'notes' => $notes,
        ]);
    }
}
