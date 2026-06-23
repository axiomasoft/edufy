<?php

declare(strict_types=1);

namespace App\Repositories\Crisis;

use App\Models\AI\CrisisEvent;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-side кризис-событий для админ-ревью (F-SAFE-1). Доступ к очереди — только супер-админ;
 * это решает контроллер через AzGuard ДО обращения сюда, репозиторий лишь компонует выборку.
 */
final readonly class CrisisEventReadRepository
{
    /**
     * Очередь ревью с фильтром по факту проверки:
     * reviewed=false — непроверенные (reviewed_at IS NULL), reviewed=true — уже отревьюенные.
     *
     * @return Collection<int, CrisisEvent>
     */
    public function queue(?bool $reviewed = null): Collection
    {
        return CrisisEvent::query()
            ->when($reviewed === false, fn ($query) => $query->awaitingReview())
            ->when($reviewed === true, fn ($query) => $query->reviewed())
            ->orderByDesc('detected_at')
            ->get();
    }
}
