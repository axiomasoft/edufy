<?php

declare(strict_types=1);

namespace App\Repositories\KnowledgeMap;

use App\Models\Identity\KnowledgeMap;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-side карты знаний ученика. Видимость (опекун-владелец либо сам ученик) решается
 * в контроллере через GuardianGuard/owner-guard ДО обращения сюда — репозиторий лишь
 * достаёт уже разрешённые к показу записи. У ученика без карты вернётся пустая коллекция.
 */
final readonly class KnowledgeMapReadRepository
{
    /**
     * Карта знаний ученика: по теме сверху, затем по дисциплине — стабильный порядок выдачи.
     *
     * @return Collection<int, KnowledgeMap>
     */
    public function listForStudent(string $studentId): Collection
    {
        return KnowledgeMap::query()
            ->forStudent($studentId)
            ->orderBy('discipline_id')
            ->orderBy('topic')
            ->orderBy('subtopic')
            ->get();
    }
}
