<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use AiCore\Domain\Enums\CrisisReviewVerdict;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Policies\CrisisEventPolicy;
use Illuminate\Support\Collection;
use LogicException;

final readonly class ReviewCrisisEvent
{
    public function __construct(private CrisisEventPolicy $policy) {}

    /** @return Collection<int, AiCrisisEvent> */
    public function pendingQueue(int $limit = 100): Collection
    {
        return AiCrisisEvent::query()
            ->whereNull('reviewed_at')
            ->orderBy('detected_at')
            ->limit($limit)
            ->get();
    }

    public function execute(string $eventId, string $reviewerId, CrisisReviewVerdict $verdict, ?string $notes = null): void
    {
        $event = AiCrisisEvent::query()->whereKey($eventId)->firstOrFail();
        if (! $this->policy->review(actorId: $reviewerId, event: $event)) {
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
