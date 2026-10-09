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
    public function __construct(private CrisisEventPolicy|false|null $policy = null) {}

    /** @return Collection<int, AiCrisisEvent> */
    public function pendingQueue(int $limit = 100): Collection
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.crisis.reviewcrisisevent.pendingQueue');
        return AiCrisisEvent::query()
            ->whereNull('reviewed_at')
            ->orderBy('detected_at')
            ->limit($limit)
            ->get();
    }

    public function execute(string $eventId, string $reviewerId, CrisisReviewVerdict $verdict, ?string $notes = null): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.crisis.reviewcrisisevent.execute');
        $event = AiCrisisEvent::query()->whereKey($eventId)->firstOrFail();
        if (! \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->policy, \AiCore\Policies\CrisisEventPolicy::class)->review(actorId: $reviewerId, event: $event)) {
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
