<?php

declare(strict_types=1);

namespace App\Repositories\Consent;

use App\Models\Identity\Consent;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-side согласий. Видимость (опекунство родителя над учеником) проверяется в контроллере
 * через GuardianGuard ДО обращения сюда — репозиторий лишь достаёт записи.
 */
final readonly class ConsentReadRepository
{
    /**
     * Текущее состояние согласий ученика: по одной (последней) записи на каждый тип.
     *
     * DISTINCT ON (type) + сортировка granted_at DESC, seq DESC => latest-per-type одним
     * запросом. seq — детерминированный тайбрейкер: при совпадении granted_at до микросекунды
     * (grant+revoke в одну секунду) «последней» гарантированно станет позже вставленная строка.
     *
     * @return Collection<int, Consent>
     */
    public function latestStatePerType(string $studentId): Collection
    {
        return Consent::query()
            ->where('student_id', $studentId)
            ->orderBy('type')
            ->orderByDesc('granted_at')
            ->orderByDesc('seq')
            ->distinct('type')
            ->get();
    }
}
