<?php

declare(strict_types=1);

namespace App\Repositories\Crisis;

use App\Enums\AI\CrisisVerdict;
use App\Models\AI\CrisisEvent;
use Illuminate\Support\Carbon;

/**
 * Write-side кризис-события: проставление вердикта ручного ревью. Транзакцию открывает
 * Action — репозиторий лишь сохраняет строку и работает внутри неё.
 */
final readonly class CrisisEventStoreRepository
{
    public function markReviewed(
        CrisisEvent $event,
        CrisisVerdict $verdict,
        string $reviewerId,
        ?string $notes,
        Carbon $reviewedAt,
    ): CrisisEvent {
        $event->forceFill([
            'review_verdict' => $verdict,
            'reviewed_by' => $reviewerId,
            'reviewed_at' => $reviewedAt,
            'notes' => $notes,
        ])->save();

        return $event->refresh();
    }
}
