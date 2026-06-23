<?php

declare(strict_types=1);

namespace App\Actions\Crisis;

use App\Actions\Audit\WriteAuditLogAction;
use App\Enums\AI\CrisisVerdict;
use App\Models\AI\CrisisEvent;
use App\Models\User\User;
use App\Repositories\Crisis\CrisisEventStoreRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Вынесение вердикта ручного ревью кризис-события (F-SAFE-1). Вердикт питает eval-набор
 * детекции, поэтому факт ревью обязан попасть в журнал.
 *
 * Всё в одной транзакции: либо событие отмечено отревьюенным И появилась ровно одна запись
 * аудита (crisis.reviewed), либо ничего — журнал не должен расходиться с фактом.
 */
final readonly class ReviewCrisisEventAction
{
    public function __construct(
        private CrisisEventStoreRepository $store,
        private WriteAuditLogAction $writeAuditLog,
    ) {}

    public function execute(
        CrisisEvent $event,
        User $reviewer,
        CrisisVerdict $verdict,
        ?string $notes,
        ?string $ip,
    ): CrisisEvent {
        return DB::transaction(function () use ($event, $reviewer, $verdict, $notes, $ip): CrisisEvent {
            $reviewed = $this->store->markReviewed(
                event: $event,
                verdict: $verdict,
                reviewerId: (string) $reviewer->getKey(),
                notes: $notes,
                reviewedAt: Carbon::now(),
            );

            $this->writeAuditLog->handle(
                actorId: (string) $reviewer->getKey(),
                action: 'crisis.reviewed',
                objectType: 'crisis_event',
                objectId: (string) $reviewed->getKey(),
                // Только обезличенные метаданные — сырой фрагмент диалога в журнал не попадает.
                payload: [
                    'verdict' => $verdict->value,
                ],
                ip: $ip,
            );

            return $reviewed;
        });
    }
}
